<?php

declare(strict_types=1);

use Gcob\LaraSpecFirst\Contract\EncodingDefaults;
use Gcob\LaraSpecFirst\Contract\HttpMethod;
use Gcob\LaraSpecFirst\Contract\Operation;
use Gcob\LaraSpecFirst\Contract\PathTemplate;
use Gcob\LaraSpecFirst\Contract\QueryParameter;
use Gcob\LaraSpecFirst\Contract\RequestBody;
use Gcob\LaraSpecFirst\Contract\Schema;
use Gcob\LaraSpecFirst\Contract\SchemaType;
use Gcob\LaraSpecFirst\Generation\DeepObjectArrays;
use Gcob\LaraSpecFirst\Generation\Exceptions\ConflictingInputException;
use Gcob\LaraSpecFirst\Generation\InRule;
use Gcob\LaraSpecFirst\Generation\PatchReading;
use Gcob\LaraSpecFirst\Generation\RuleSet;
use Gcob\LaraSpecFirst\Generation\RuleSetBuilder;
use Gcob\LaraSpecFirst\Generation\RuleSetOptions;
use Gcob\LaraSpecFirst\Generation\RuleWalk;
use Gcob\LaraSpecFirst\Parsing\Version\OpenApi30Strategy;
use Gcob\LaraSpecFirst\Parsing\Version\OpenApi31Strategy;
use Gcob\LaraSpecFirst\Validation\MultipleOf;
use Gcob\LaraSpecFirst\Validation\NullOrAbsent;
use Gcob\LaraSpecFirst\Validation\WholeNumber;

/*
 * One rule set, asserted rule by rule.
 *
 * **Two halves, and the second is the one that makes the first safe to ship.**
 * What this pass translates is small on purpose; what it does not translate has
 * to leave a finding naming the keyword and the field, because a rule set that
 * is silently incomplete is the failure this package exists against. So every
 * case below asserts one of the two, and the pair of them is the contract.
 *
 * @see docs/guide/code-generation/request-validation.md — "Every constraint maps or reports"
 */

/**
 * A schema of scalar properties, named rather than positional.
 *
 * @param  array<string, Schema>  $properties
 * @param  list<string>  $required
 */
function objectSchema(array $properties, array $required = []): Schema
{
    return new Schema(types: [SchemaType::Object], properties: $properties, required: $required);
}

/**
 * One operation carrying a body, a set of query parameters, or both.
 *
 * @param  array<string, Schema>  $content
 * @param  list<QueryParameter>  $query
 * @param  array<string, array<string, string>>  $encoding  media type, then part, then its `contentType`
 * @param  EncodingDefaults|null  $encodingDefaults  null is a body built by hand, which gets the widest table
 */
function operationWithInput(
    string $method = 'post',
    array $content = [],
    bool $bodyRequired = true,
    array $query = [],
    string $path = '/things',
    array $encoding = [],
    ?EncodingDefaults $encodingDefaults = null,
): Operation {
    return new Operation(
        index: 0,
        method: HttpMethod::from($method),
        path: PathTemplate::fromString($path),
        operationId: 'doThing',
        requestBody: $content === [] ? null : new RequestBody($content, $bodyRequired, $encoding, $encodingDefaults ?? new EncodingDefaults),
        queryParameters: $query,
    );
}

/**
 * The rule set of an operation whose JSON body is one object schema.
 *
 * @param  array<string, Schema>  $properties
 * @param  list<string>  $required
 * @return array<string, list<string|InRule|MultipleOf|NullOrAbsent|WholeNumber>>
 */
function rulesFor(array $properties, array $required = [], string $method = 'post'): array
{
    return RuleSetBuilder::for(operationWithInput(
        method: $method,
        content: ['application/json' => objectSchema($properties, $required)],
    ), new RuleSetOptions)->rules;
}

// --- The four types this pass maps, and the one rule each becomes ---

it('maps a scalar type to the rule that means the same thing', function (
    SchemaType $type,
    array $rules,
): void {
    expect(rulesFor(['field' => new Schema(types: [$type])]))->toEqual(['field' => ['sometimes', ...$rules]]);
})->with([
    'string' => [SchemaType::String, ['string']],
    // A JSON body keeps its types, so `"42"` is not an integer and `true` is not one either: `:strict` is what
    // Laravel's loose `integer`, `numeric` and `boolean` do not do. An integer is the package's `WholeNumber` beside
    // `numeric`: it accepts a whole number written as a float (`1.0`), and refuses text, a boolean and a fraction.
    'integer' => [SchemaType::Integer, [new WholeNumber, 'numeric']],
    // `numeric` rather than `number`: Laravel has no rule by that name, and
    // `numeric` is what accepts both an integer and a float.
    'number' => [SchemaType::Number, ['numeric:strict']],
    'boolean' => [SchemaType::Boolean, ['boolean:strict']],
]);

it('keeps the loose scalar rules for a query parameter and a form field', function (): void {
    $scalars = [
        'count' => new Schema(types: [SchemaType::Integer]),
        'ratio' => new Schema(types: [SchemaType::Number]),
    ];

    // The trap: the body is JSON, and the query walk comes after it on the same operation.
    $queried = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['name' => new Schema(types: [SchemaType::String])])],
        query: [
            new QueryParameter('limit', $scalars['count']),
            new QueryParameter('scale', $scalars['ratio']),
        ],
    ), new RuleSetOptions)->rules;
    $form = RuleSetBuilder::for(operationWithInput(
        content: ['application/x-www-form-urlencoded' => objectSchema($scalars)],
    ), new RuleSetOptions)->rules;
    $multipart = RuleSetBuilder::for(operationWithInput(
        content: ['multipart/form-data' => objectSchema($scalars)],
    ), new RuleSetOptions)->rules;

    expect($queried['limit'])->toBe(['sometimes', 'integer', 'numeric'])
        ->and($queried['scale'])->toBe(['sometimes', 'numeric'])
        ->and($form['count'])->toBe(['sometimes', 'integer', 'numeric'])
        ->and($form['ratio'])->toBe(['sometimes', 'numeric'])
        ->and($multipart['count'])->toBe(['sometimes', 'integer', 'numeric'])
        ->and($multipart['ratio'])->toBe(['sometimes', 'numeric']);
});

// `a.b` and `items.*` are as much the body as a top-level key is.
it('reads every level of a JSON body as strict', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema([
        'a' => objectSchema(['b' => new Schema(types: [SchemaType::Integer])]),
        'items' => new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Number])),
        'flags' => new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Boolean])),
    ])]), new RuleSetOptions);

    expect($set->rules['a.b'])->toEqual(['sometimes', new WholeNumber, 'numeric'])
        ->and($set->rules['items.*'])->toBe(['numeric:strict'])
        ->and($set->rules['flags.*'])->toBe(['boolean:strict']);
});

// The rule compares the float itself, so a JSON integer is judged by its exact value and the rule set has nothing to say
// about a float, for any bound. The one exception is an enumeration value of 1e14 or more sent as a float, which
// `Rule::in` compares as text and refuses (the guide states it), so its row asserts the missing finding, not the answer.
it('says nothing about a float for a JSON integer', function (array $properties): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema($properties)]), new RuleSetOptions);

    expect($set->findings)->toBe([])
        ->and($set->stricter)->toBe([]);
})->with([
    'an unbounded integer' => [['n' => new Schema(types: [SchemaType::Integer])]],
    'a lower bound only' => [['n' => new Schema(types: [SchemaType::Integer], minimum: 18)]],
    'format int32' => [['n' => new Schema(types: [SchemaType::Integer], format: 'int32')]],
    'an enumeration' => [['n' => new Schema(types: [SchemaType::Integer], enum: [1, 100000000000000])]],
    'a list of integers' => [['xs' => new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Integer]))]],
]);

// `numeric` goes beside the rule of the package: Laravel finds the number `min`, `max`, `gt` and `lt` compare by the
// name of a rule, and an object has none, so without it they would compare the length of the text.
it('keeps a rule named numeric beside the whole number, whatever bounds the integer has', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema([
        'n' => new Schema(types: [SchemaType::Integer], minimum: 5.0, maximum: 100.0, multipleOf: 5.0),
    ])]), new RuleSetOptions);

    expect($set->rules['n'])->toEqual(['sometimes', new WholeNumber, 'numeric', 'min:5', 'max:100', new MultipleOf('5')])
        ->and($set->usesWholeNumber())->toBeTrue()
        ->and($set->usesMultipleOf())->toBeTrue();
});

// Laravel's `multiple_of` throws on a number PHP cannot hold, in a body and in the query alike (a JSON `1e400` is read
// as `INF`, and a text exponent past 64 bits cannot be read), so no field keeps it: every `multipleOf` is the package's
// `MultipleOf`, whatever the media type, the type, the level and the input.
it('writes the package rule for multipleOf on every field', function (array $mediaTypes, SchemaType $type, string $where): void {
    $field = new Schema(types: [$type], multipleOf: 2.0);
    [$body, $key] = [
        'a top-level field' => [objectSchema(['field' => $field]), 'field'],
        'a nested field' => [objectSchema(['a' => objectSchema(['b' => $field])]), 'a.b'],
        'a list element' => [objectSchema(['xs' => new Schema(types: [SchemaType::Array], items: $field)]), 'xs.*'],
        'a map value' => [objectSchema(['meta' => new Schema(types: [SchemaType::Object], properties: ['id' => $field], additionalPropertiesSchema: $field)]), 'meta.*'],
    ][$where];
    $set = RuleSetBuilder::for(operationWithInput(content: array_fill_keys($mediaTypes, $body)), new RuleSetOptions);

    expect($set->rules[$key])->toContainEqual(new MultipleOf('2'))
        ->and(array_filter($set->rules[$key], static fn (mixed $rule): bool => is_string($rule) && str_starts_with($rule, 'multiple_of')))->toBe([])
        ->and($set->usesMultipleOf())->toBeTrue();
})->with([
    'JSON' => [['application/json']],
    'JSON and a form' => [['application/json', 'application/x-www-form-urlencoded']],
    'JSON and multipart' => [['application/json', 'multipart/form-data']],
    'a form' => [['application/x-www-form-urlencoded']],
    'multipart' => [['multipart/form-data']],
])->with([
    'an integer' => [SchemaType::Integer],
    'a number' => [SchemaType::Number],
])->with(['a top-level field', 'a nested field', 'a list element', 'a map value']);

it('writes the package rule for multipleOf on a query parameter', function (SchemaType $type): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [new QueryParameter('limit', new Schema(types: [$type], multipleOf: 2.0))],
    ), new RuleSetOptions);

    expect($set->rules['limit'])->toEqual(['sometimes', ...($type === SchemaType::Integer ? ['integer', 'numeric'] : ['numeric']), new MultipleOf('2')])
        ->and($set->usesMultipleOf())->toBeTrue();
})->with(['an integer' => [SchemaType::Integer], 'a number' => [SchemaType::Number]]);

// A form name beside the names PHP nests under it is judged behind a shape check, and its rule list is the same list.
it('writes the package rule for multipleOf on a form name judged by shape', function (string $mediaType): void {
    $integer = new Schema(types: [SchemaType::Integer], multipleOf: 2.0);
    $set = RuleSetBuilder::for(operationWithInput(content: [$mediaType => objectSchema(['page' => $integer, 'page[size]' => $integer])]), new RuleSetOptions);

    expect($set->whenNotArray)->toHaveKey('page')
        ->and($set->rules['page'])->toContainEqual(new MultipleOf('2'))
        ->and($set->rules['page.size'])->toContainEqual(new MultipleOf('2'))
        ->and($set->usesMultipleOf())->toBeTrue();
})->with(['application/x-www-form-urlencoded', 'multipart/form-data']);

// The divisor is the text `multiple_of:` held: a whole float without its `.0`, a fraction as PHP prints it.
it('gives the package rule the divisor multiple_of had', function (float $divisor, string $text): void {
    $field = new Schema(types: [SchemaType::Number], multipleOf: $divisor);
    $body = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(['field' => $field])]), new RuleSetOptions);
    $query = RuleSetBuilder::for(operationWithInput(method: 'get', query: [new QueryParameter('field', $field)]), new RuleSetOptions);

    expect($body->rules['field'])->toEqual(['sometimes', 'numeric:strict', new MultipleOf($text)])
        ->and($query->rules['field'])->toEqual(['sometimes', 'numeric', new MultipleOf($text)]);
})->with([
    'a whole float' => [5.0, '5'],
    'a quarter' => [0.25, '0.25'],
    'a tenth' => [0.1, '0.1'],
    'a hundred quintillion' => [1e20, '1.0E+20'],
    'a tiny fraction' => [1.5e-7, '1.5E-7'],
]);

// Refusing a number PHP cannot hold is a stated limit, with no finding in the generated file: the field is judged and
// nothing more is left unenforced than for a field without `multipleOf`.
it('says nothing new about multipleOf', function (): void {
    $plain = new Schema(types: [SchemaType::Number]);
    $multiple = new Schema(types: [SchemaType::Number], multipleOf: 2.0);
    $bodyOf = static fn (Schema $field): RuleSet => RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['field' => $field]), 'application/x-www-form-urlencoded' => objectSchema(['field' => $field])],
        query: [new QueryParameter('q', $field)],
    ), new RuleSetOptions);
    $without = $bodyOf($plain);
    $with = $bodyOf($multiple);

    expect($with->findings)->toBe($without->findings)
        ->and($with->stricter)->toBe($without->stricter)
        ->and($with->information)->toBe($without->information)
        ->and($with->leavesUnenforced())->toBe($without->leavesUnenforced());
});

// A body that is JSON and a form judges an integer by its exact value, as a JSON-only body does, and passes the text a
// form carries: the value's PHP type tells them apart. `numeric` still goes beside it, and the bounds follow it.
it('judges an integer of a body that is JSON and a form by its exact value, accepting its text', function (string $mediaType, Closure $schema, array $rules, string $key): void {
    $body = $schema();
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $body, $mediaType => $body]), new RuleSetOptions);

    expect($set->rules[$key])->toEqual($rules)
        ->and($set->usesWholeNumber())->toBeTrue();
})->with(function (): Generator {
    $integer = new Schema(types: [SchemaType::Integer]);
    $pair = [new WholeNumber(acceptsText: true), 'numeric'];

    foreach (['application/x-www-form-urlencoded', 'multipart/form-data'] as $mediaType) {
        yield "$mediaType, a top-level field" => [$mediaType, fn (): Schema => objectSchema(['field' => $integer]), ['sometimes', ...$pair], 'field'];
        yield "$mediaType, a nested object" => [$mediaType, fn (): Schema => objectSchema(['a' => objectSchema(['b' => $integer])]), ['sometimes', ...$pair], 'a.b'];
        yield "$mediaType, a unique list's elements" => [$mediaType, fn (): Schema => objectSchema(['xs' => uniqueListOf(SchemaType::Integer)]), [...$pair, 'distinct'], 'xs.*'];
        yield "$mediaType, a bounded field" => [
            $mediaType,
            fn (): Schema => objectSchema(['field' => new Schema(types: [SchemaType::Integer], minimum: 2.0, maximum: 9.0)]),
            ['sometimes', ...$pair, 'min:2', 'max:9'],
            'field',
        ];
        yield "$mediaType, an enumeration" => [
            $mediaType,
            fn (): Schema => objectSchema(['field' => new Schema(types: [SchemaType::Integer], enum: [1, 2])]),
            ['sometimes', ...$pair, new InRule([1, 2])],
            'field',
        ];
        yield "$mediaType, a map's values" => [
            $mediaType,
            fn (): Schema => new Schema(types: [SchemaType::Object], additionalPropertiesSchema: $integer),
            $pair,
            '*',
        ];
    }
});

it('says nothing about a float for an integer a form or a query string carries', function (): void {
    $integer = new Schema(types: [SchemaType::Integer]);
    $form = RuleSetBuilder::for(operationWithInput(content: ['application/x-www-form-urlencoded' => objectSchema(['one' => $integer])]), new RuleSetOptions);
    $query = RuleSetBuilder::for(operationWithInput(method: 'get', query: [new QueryParameter('limit', $integer)]), new RuleSetOptions);

    expect($form->rules['one'])->toBe(['sometimes', 'integer', 'numeric'])
        ->and($query->rules['limit'])->toBe(['sometimes', 'integer', 'numeric'])
        ->and($form->usesWholeNumber())->toBeFalse()
        ->and($query->usesWholeNumber())->toBeFalse()
        ->and($form->stricter)->toBe([])
        ->and($query->stricter)->toBe([]);
});

it('reads nullability off the type list', function (): void {
    expect(rulesFor(['field' => new Schema(types: [SchemaType::String, SchemaType::Null])]))
        ->toBe(['field' => ['sometimes', 'nullable', 'string']]);
});

// --- Presence, which is where the method and the body's own required flag meet ---

// JSON Schema's `required` asks for the key; Laravel's refuses `null`, `""`,
// `[]` and `{}`. So `required` is kept only where the type rule refuses every
// empty value anyway, and every other type asks for the key with `present`.
it('asks for a required key the way its type allows', function (SchemaType $type, string $rule): void {
    expect(rulesFor(['field' => new Schema(types: [$type])], ['field']))
        ->toEqual(['field' => array_values(array_filter([$rule, ...(array) match ($type) {
            SchemaType::String => 'string',
            SchemaType::Integer => [new WholeNumber, 'numeric'],
            SchemaType::Number => 'numeric:strict',
            SchemaType::Boolean => 'boolean:strict',
            SchemaType::Array, SchemaType::Object => 'array',
            SchemaType::Null => null,
        }, $type === SchemaType::Array ? 'list' : null]))]);
})->with([
    // `""` is a string the contract allows unless it says `minLength`.
    'a string' => [SchemaType::String, 'present'],
    // `[]` and `{}` are values the contract allows unless it says otherwise.
    'an array' => [SchemaType::Array, 'present'],
    'an object' => [SchemaType::Object, 'present'],
    // The type rule refuses every empty value here, so the two rules agree.
    'an integer' => [SchemaType::Integer, 'required'],
    'a number' => [SchemaType::Number, 'required'],
    'a boolean' => [SchemaType::Boolean, 'required'],
]);

it('asks only for the key when a required property states no type', function (): void {
    expect(rulesFor(['field' => new Schema], ['field']))->toBe(['field' => ['present']]);
});

// Laravel's `required` refuses `null`, and a schema requiring a nullable
// property is asking for the key rather than for a value.
it('asks for the key rather than a value when a required property may be null', function (): void {
    $schema = new Schema(types: [SchemaType::String, SchemaType::Null]);

    expect(rulesFor(['name' => $schema], ['name']))
        ->toBe(['name' => ['present', 'nullable', 'string']]);
});

it('leaves a property the schema does not require optional', function (): void {
    expect(rulesFor(['name' => new Schema(types: [SchemaType::String])]))
        ->toBe(['name' => ['sometimes', 'string']]);
});

// Scenario: PUT requires the full body / PATCH makes the same fields optional.
it('reads the required list on a PUT and reads it as empty on a PATCH', function (
    string $method,
    string $stringPresence,
    string $booleanPresence,
): void {
    $properties = [
        'title' => new Schema(types: [SchemaType::String]),
        'body' => new Schema(types: [SchemaType::String]),
        'published' => new Schema(types: [SchemaType::Boolean]),
    ];

    expect(rulesFor($properties, ['title', 'body', 'published'], $method))->toBe([
        'title' => [$stringPresence, 'string'],
        'body' => [$stringPresence, 'string'],
        'published' => [$booleanPresence, 'boolean:strict'],
    ]);
})->with([
    'put' => ['put', 'present', 'required'],
    'patch' => ['patch', 'sometimes', 'sometimes'],
]);

// "And every other constraint from the schema survives" — the scenario's second
// line, which is the one a naive implementation drops by rebuilding the rule
// set from the method instead of from the schema.
it('keeps every other rule when a PATCH empties the required list', function (): void {
    $properties = ['name' => new Schema(types: [SchemaType::String, SchemaType::Null])];

    expect(rulesFor($properties, ['name'], 'patch'))
        ->toBe(['name' => ['sometimes', 'nullable', 'string']]);
});

// A plain `required` on an optional body would refuse a request the contract
// allows, which is the one direction worse than a missing rule.
it('does not require a lone property when the whole body may be absent', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(
            ['name' => new Schema(types: [SchemaType::String])],
            ['name'],
        )],
        bodyRequired: false,
    ), new RuleSetOptions);

    // One required property has no sibling to name, and Laravel cannot tell an absent body from an empty
    // one: the request reads the raw JSON itself, so the finding is gone and the key is listed.
    expect($set->rules)->toBe(['name' => ['sometimes', 'string']])
        ->and($set->requiredOnceSent)->toBe(['name' => 'present'])
        ->and(implode('', $set->findings))->not->toContain('may be absent entirely');
});

// The finding is about a required key with no sibling to name. A body that
// declares one key and requires none has nothing to say, and the finding used to
// fire anyway, with an empty name.
it('says nothing about an absent body that declares one optional property', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['name' => new Schema(types: [SchemaType::String])])],
        bodyRequired: false,
    ), new RuleSetOptions);

    expect($set->rules)->toBe(['name' => ['sometimes', 'string']])
        ->and(implode('', $set->findings))->not->toContain('may be absent entirely')
        ->and(implode('', $set->findings))->not->toContain('requires  ');
});

// An empty content is refused by the request itself for a required body with no content type or a JSON one.
// What stays ambiguous is a form: its fields need not show in the raw content, so one with a type and no
// field passes, and the file says so wherever the body is required and read as a form.
it('says that an empty form is not read as an absent body when the body is required', function (array $media, bool $required, bool $says): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: array_fill_keys($media, objectSchema(['q' => new Schema(types: [SchemaType::String])])),
        bodyRequired: $required,
    ), new RuleSetOptions);

    expect(str_contains(implode("\n", $set->findings), 'a form with a `Content-Type` and no field'))->toBe($says);
})->with([
    'urlencoded, required' => [['application/x-www-form-urlencoded'], true, true],
    'multipart, required' => [['multipart/form-data'], true, true],
    'JSON and a form, required' => [['application/json', 'multipart/form-data'], true, true],
    'a form, optional' => [['multipart/form-data'], false, false],
    'JSON only, required' => [['application/json'], true, false],
]);

// The finding is about a form no rule refuses. A required key asked with `present` or `required` already refuses
// an empty form, so there the finding would be noise. A key that only follows another (`dependentRequired`), one
// the request leaves unchecked, a `readOnly` one and a `PATCH` ask nothing of an empty form: the finding stays.
it('drops the empty-form finding when a required field already refuses an empty form', function (
    array $media,
    string $method,
    Schema $body,
    bool $says,
): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: $method,
        content: array_fill_keys($media, $body),
    ), new RuleSetOptions);

    expect(str_contains(implode("\n", $set->findings), 'a form with a `Content-Type` and no field'))->toBe($says);
})->with([
    'a required string' => [
        ['application/x-www-form-urlencoded'], 'post',
        objectSchema(['a' => new Schema(types: [SchemaType::String]), 'b' => new Schema(types: [SchemaType::String])], ['a']),
        false,
    ],
    'a required integer' => [
        ['multipart/form-data'], 'post',
        objectSchema(['a' => new Schema(types: [SchemaType::Integer])], ['a']),
        false,
    ],
    'a required file part' => [
        ['multipart/form-data'], 'post',
        objectSchema(['cover' => new Schema(types: [SchemaType::String], isFilePart: true)], ['cover']),
        false,
    ],
    'a required name properties does not declare' => [
        ['multipart/form-data'], 'post',
        objectSchema(['q' => new Schema(types: [SchemaType::String])], ['id']),
        false,
    ],
    'JSON and a form, a required name PHP does not rewrite' => [
        ['application/json', 'multipart/form-data'], 'post',
        objectSchema(['a' => new Schema(types: [SchemaType::String])], ['a']),
        false,
    ],
    'a PATCH with a required list' => [
        ['multipart/form-data'], 'patch',
        objectSchema(['a' => new Schema(types: [SchemaType::String])], ['a']),
        true,
    ],
    'a required readOnly property alone' => [
        ['multipart/form-data'], 'post',
        objectSchema(['id' => new Schema(types: [SchemaType::Integer], readOnly: true)], ['id']),
        true,
    ],
    'a required name withheld by a collision' => [
        ['multipart/form-data'], 'post',
        objectSchema(
            ['user.name' => new Schema(types: [SchemaType::String]), 'user_name' => new Schema(types: [SchemaType::String])],
            ['user.name'],
        ),
        true,
    ],
    'a property required only through dependentRequired' => [
        ['multipart/form-data'], 'post',
        new Schema(
            types: [SchemaType::Object],
            properties: ['card' => new Schema(types: [SchemaType::String]), 'postcode' => new Schema(types: [SchemaType::String])],
            dependentRequired: ['card' => ['postcode']],
        ),
        true,
    ],
    'JSON and a form, the only required name PHP rewrites' => [
        ['application/json', 'multipart/form-data'], 'post',
        objectSchema(['user.name' => new Schema(types: [SchemaType::String])], ['user.name']),
        true,
    ],
]);

// An optional body with two required properties asks each through the other, so a form that sends none of them is
// accepted, and no rule can tell it from an absent body. A JSON body has the raw content to read, so only a body read
// as a form says so.
it('says that an optional form body requiring two properties accepts a form with none of them', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['multipart/form-data' => objectSchema(
            ['a' => new Schema(types: [SchemaType::String]), 'b' => new Schema(types: [SchemaType::String])],
            ['a', 'b'],
        )],
        bodyRequired: false,
    ), new RuleSetOptions);

    expect(implode("\n", $set->findings))->toContain('from a form that sends none of the body\'s keys, since both leave every key out of the data, so the form is accepted, which the contract refuses');
});

// The finding is about a form, since the request closes the JSON gap itself: it is written for a body read as a
// form, alone or beside JSON, and never for a body that is JSON only. It names a form, not `{}`.
it('says what an optional body lets through only when it is read as a form', function (
    array $media,
    array $properties,
    array $required,
    ?string $says,
): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: array_fill_keys($media, objectSchema(
            array_fill_keys($properties, new Schema(types: [SchemaType::String])),
            array_values($required),
        )),
        bodyRequired: false,
    ), new RuleSetOptions);
    $findings = implode("\n", $set->findings);

    expect(str_contains($findings, 'may be absent entirely'))->toBe($says !== null)
        ->and($findings)->not->toContain('`{}`');

    if ($says !== null) {
        expect($findings)->toContain($says)
            ->toContain('a form that sends none of the body\'s keys');
    }
})->with([
    'JSON only' => [['application/json'], ['a', 'b'], ['a'], null],
    'a form only, one name' => [['multipart/form-data'], ['a', 'b'], ['a'], 'so it is required only when another key of the body is sent'],
    'a form only, two names' => [['multipart/form-data'], ['a', 'b'], ['a', 'b'], 'so each is required only when another key of the body is sent'],
    'JSON and a form, one name' => [['application/json', 'multipart/form-data'], ['a', 'b'], ['a'], 'so it is required only when another key of the body is sent'],
    'JSON and a form, two names' => [['application/json', 'application/x-www-form-urlencoded'], ['a', 'b'], ['a', 'b'], 'so each is required only when another key of the body is sent'],
    'a form only, no sibling' => [['multipart/form-data'], ['a'], ['a'], 'declares nothing else'],
]);

// The keys an optional JSON body must carry once it is sent, which the rules ask for only through a sibling: the rule
// each would get in a required body. The request reads them from the raw content, since a rule cannot see `{}`.
it('lists the keys an optional JSON body requires once it is sent', function (
    array $media,
    string $method,
    bool $bodyRequired,
    Schema $body,
    array $expected,
): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: $method,
        content: array_fill_keys($media, $body),
        bodyRequired: $bodyRequired,
    ), new RuleSetOptions);

    expect($set->requiredOnceSent)->toBe($expected);
})->with([
    'a string and an integer' => [
        ['application/json'], 'post', false,
        objectSchema(['a' => new Schema(types: [SchemaType::String]), 'n' => new Schema(types: [SchemaType::Integer])], ['a', 'n']),
        ['a' => 'present', 'n' => 'required'],
    ],
    'a nullable string' => [
        ['application/json'], 'post', false,
        objectSchema(['a' => new Schema(types: [SchemaType::String, SchemaType::Null])], ['a']),
        ['a' => 'present'],
    ],
    'a name properties does not declare' => [
        ['application/json'], 'post', false,
        objectSchema(['a' => new Schema(types: [SchemaType::String])], ['ghost']),
        ['ghost' => 'present'],
    ],
    'a readOnly name and a name with a star left out' => [
        ['application/json'], 'post', false,
        objectSchema(
            [
                'id' => new Schema(types: [SchemaType::Integer], readOnly: true),
                'x*y' => new Schema(types: [SchemaType::String]),
                'b' => new Schema(types: [SchemaType::String]),
            ],
            ['id', 'x*y', 'b'],
        ),
        ['b' => 'present'],
    ],
    'nothing required' => [
        ['application/json'], 'post', false,
        objectSchema(['a' => new Schema(types: [SchemaType::String])]),
        [],
    ],
    'a required body' => [
        ['application/json'], 'post', true,
        objectSchema(['a' => new Schema(types: [SchemaType::String])], ['a']),
        [],
    ],
    'a PATCH' => [
        ['application/json'], 'patch', false,
        objectSchema(['a' => new Schema(types: [SchemaType::String])], ['a']),
        [],
    ],
    'a form only' => [
        ['multipart/form-data'], 'post', false,
        objectSchema(['a' => new Schema(types: [SchemaType::String])], ['a']),
        [],
    ],
    'JSON and a form, the rewritten name left out' => [
        ['application/json', 'multipart/form-data'], 'post', false,
        objectSchema(
            ['user.name' => new Schema(types: [SchemaType::String]), 'a' => new Schema(types: [SchemaType::String])],
            ['user.name', 'a'],
        ),
        ['a' => 'present'],
    ],
]);

/**
 * An object schema that allows `null`, which is the root of a body that may be `null` or whole.
 *
 * @param  array<string, Schema>  $properties
 * @param  list<string>  $required
 */
function nullableObjectSchema(array $properties, array $required = []): Schema
{
    return new Schema(types: [SchemaType::Object, SchemaType::Null], properties: $properties, required: $required);
}

/**
 * A nullable root that requires `street`, `age` (an integer) and the dotted `user.name`, beside an optional `note`.
 */
function nullableAddressSchema(): Schema
{
    return nullableObjectSchema(
        [
            'street' => new Schema(types: [SchemaType::String]),
            'age' => new Schema(types: [SchemaType::Integer]),
            'user.name' => new Schema(types: [SchemaType::String]),
            'note' => new Schema(types: [SchemaType::String]),
        ],
        ['street', 'age', 'user.name'],
    );
}

// `null` is a body the contract allows, and it reaches the rules as `[]`, so a plain `present` on a required key would
// refuse it. A required body whose root allows `null` therefore asks for each required key through its siblings, as an
// optional body does: nothing sent, nothing required. What a rule cannot see, `{}`, is the request's to refuse from the
// raw content, so the map lists the names it reads, as written, with the rule a required body would give each.
it('asks a nullable body\'s required keys through each other', function (
    array $media,
    string $method,
    Schema $body,
    array $asked,
    array $once,
    array $says,
): void {
    $set = RuleSetBuilder::for(operationWithInput(method: $method, content: array_fill_keys($media, $body)), new RuleSetOptions);

    foreach ($asked as $key => $rule) {
        expect($set->rules[$key][0] ?? null)->toBe($rule);
    }

    expect($set->requiredOnceSent)->toBe($once);

    foreach ($says as $text) {
        expect(implode("\n", $set->findings))->toContain($text);
    }
})->with([
    'JSON only, three required and one optional' => [
        ['application/json'], 'post', nullableAddressSchema(),
        [
            'street' => 'present_with:age,user\.name,note',
            'age' => 'present_with:street,user\.name,note',
            'user\.name' => 'present_with:street,age,note',
            'note' => 'sometimes',
        ],
        ['street' => 'present', 'age' => 'required', 'user.name' => 'present'],
        [],
    ],
    'JSON and a form: both keys of a rewritten sibling, and the rewritten name left out of the map' => [
        ['application/json', 'application/x-www-form-urlencoded'], 'post', nullableAddressSchema(),
        [
            'street' => 'present_with:age,user\.name,user_name,note',
            'age' => 'present_with:street,user\.name,user_name,note',
            'user\.name' => 'sometimes',
        ],
        ['street' => 'present', 'age' => 'required'],
        [],
    ],
    'a lone undeclared name has no rule, keeps its finding and is in the map' => [
        ['application/json'], 'post', nullableObjectSchema([], ['ghost']),
        [],
        ['ghost' => 'present'],
        ['The body requires `ghost` without declaring it under `properties`, so the request asks for the key'],
    ],
    'a lone readOnly name is sometimes, out of the map, and keeps its finding' => [
        ['application/json'], 'post', nullableObjectSchema(['id' => new Schema(types: [SchemaType::Integer], readOnly: true)], ['id']),
        ['id' => 'sometimes'],
        [],
        ['`id` is `readOnly` and required'],
    ],
    'the same body not nullable asks as it always did' => [
        ['application/json'], 'post', objectSchema(
            ['street' => new Schema(types: [SchemaType::String]), 'age' => new Schema(types: [SchemaType::Integer])],
            ['street', 'age'],
        ),
        ['street' => 'present', 'age' => 'required'],
        [],
        [],
    ],
    'a form-only nullable body is not read as JSON' => [
        ['multipart/form-data'], 'post', nullableObjectSchema(
            ['street' => new Schema(types: [SchemaType::String]), 'age' => new Schema(types: [SchemaType::Integer])],
            ['street', 'age'],
        ),
        ['street' => 'present', 'age' => 'required'],
        [],
        [],
    ],
    'a PATCH asks nothing' => [
        ['application/json'], 'patch', nullableAddressSchema(),
        ['street' => 'sometimes', 'age' => 'sometimes', 'user\.name' => 'sometimes'],
        [],
        [],
    ],
]);

// The same finding, the same reason to drop it: the body is required and read as a form, and a required key an empty
// form cannot satisfy refuses it. For a nullable body that is the request's own check of the required keys (the rules
// only follow a sibling), so the finding goes where the map is not empty and stays where it is.
it('drops the empty-form finding when a nullable required body checks its required keys', function (Schema $body, bool $says): void {
    $set = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $body,
        'application/x-www-form-urlencoded' => $body,
    ]), new RuleSetOptions);

    expect(str_contains(implode("\n", $set->findings), 'a form with a `Content-Type` and no field'))->toBe($says);
})->with([
    'a required string' => [nullableObjectSchema(['a' => new Schema(types: [SchemaType::String])], ['a']), false],
    'a required name properties does not declare' => [nullableObjectSchema(['q' => new Schema(types: [SchemaType::String])], ['id']), false],
    'the only required name is one PHP rewrites' => [nullableObjectSchema(['user.name' => new Schema(types: [SchemaType::String])], ['user.name']), true],
    'nothing required' => [nullableObjectSchema(['a' => new Schema(types: [SchemaType::String])]), true],
]);

// `required` is implicit and refuses `""` for an integer, a number or a boolean even where nothing turns `""` into
// `null`; `present_with` and `sometimes` do not. So a nullable required body adds `filled` to those, and only to those:
// not a nullable one (`filled` refuses `null`, which it allows), not a string, not an optional body (its caveat stays).
it('adds filled to a required scalar of a nullable required body only', function (
    bool $nullableBody,
    bool $bodyRequired,
    SchemaType $type,
    bool $nullableProperty,
    bool $filled,
): void {
    $property = new Schema(types: [$type, ...($nullableProperty ? [SchemaType::Null] : [])]);
    $body = new Schema(
        types: [SchemaType::Object, ...($nullableBody ? [SchemaType::Null] : [])],
        properties: ['n' => $property, 'other' => new Schema(types: [SchemaType::String])],
        required: ['n'],
    );
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $body], bodyRequired: $bodyRequired), new RuleSetOptions);

    expect(in_array('filled', $set->rules['n'], true))->toBe($filled);
})->with([
    'an integer' => [true, true, SchemaType::Integer, false, true],
    'a number' => [true, true, SchemaType::Number, false, true],
    'a boolean' => [true, true, SchemaType::Boolean, false, true],
    'a nullable integer' => [true, true, SchemaType::Integer, true, false],
    'a string' => [true, true, SchemaType::String, false, false],
    'an integer of an optional body' => [true, false, SchemaType::Integer, false, false],
    'an integer of a body that cannot be null' => [false, true, SchemaType::Integer, false, false],
]);

// --- Query parameters, whose presence is their own and never the method's ---

it('keys a query parameter by its own name and its own required flag', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [
            new QueryParameter('page', new Schema(types: [SchemaType::Integer])),
            new QueryParameter('tenant', new Schema(types: [SchemaType::String]), required: true),
        ],
    ), new RuleSetOptions);

    expect($set->rules)->toBe([
        'page' => ['sometimes', 'integer', 'numeric'],
        // `present` for the same reason a body string gets it: `?tenant=` is
        // a string the contract allows.
        'tenant' => ['present', 'string'],
    ]);
});

// `?notify=1` is as required on a PATCH as on a PUT: a query parameter is not
// part of the representation a partial update is partial about.
it('leaves a required query parameter required on a PATCH', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: ['application/json' => objectSchema(
            ['name' => new Schema(types: [SchemaType::String])],
            ['name'],
        )],
        query: [new QueryParameter('dryRun', new Schema(types: [SchemaType::Boolean]), required: true)],
    ), new RuleSetOptions);

    expect($set->rules)->toEqual([
        'name' => ['sometimes', 'string'],
        'dryRun' => ['required', new InRule(['true', 'false', '1', '0'])],
    ]);
});

// A query string is not JSON: `?tag=a&tag=b` keeps only the last value in PHP,
// and `explode: false` arrives as one string. Every rule about the shape would
// refuse a valid request, so only presence is enforced and the rest reported.
it('enforces only the presence of an array or object query parameter', function (SchemaType $type): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [new QueryParameter('tag', new Schema(types: [$type], items: new Schema(types: [SchemaType::String])), required: true)],
    ), new RuleSetOptions);

    expect($set->rules)->toBe(['tag' => ['present']])
        ->and(implode('', $set->findings))->toContain('?tag=a&tag=b');
})->with([SchemaType::Array]);

// What a parameter is sent as decides what the request can check, so the finding says which serialization it read:
// the reader of the generated file learns why a value is not checked, and from which keyword of the document.
it('names the serialization of a query parameter it does not validate', function (
    SchemaType $type,
    string $style,
    bool $explode,
    bool $required,
    array $rules,
    string $words,
): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [new QueryParameter(
            'tag',
            new Schema(types: [$type], items: new Schema(types: [SchemaType::String])),
            required: $required,
            style: $style,
            explode: $explode,
        )],
    ), new RuleSetOptions);

    expect($set->rules)->toBe(['tag' => $rules])
        ->and($set->findings)->toHaveCount(1)
        ->and($set->findings[0])->toContain('`tag` is a `query` parameter typed `'.$type->value.'`')
        ->and($set->findings[0])->toContain($words)
        ->and($set->documentFaults)->toBe([]);
})->with([
    'an array, form and exploded' => [SchemaType::Array, 'form', true, true, ['present'], '?tag=a&tag=b'],
    'an array, form and not exploded' => [SchemaType::Array, 'form', false, true, ['present'], 'one string'],
    'an array, space delimited' => [SchemaType::Array, 'spaceDelimited', false, true, ['present'], 'one string'],
    'an array, pipe delimited' => [SchemaType::Array, 'pipeDelimited', false, true, ['present'], 'one string'],
    'an array, deepObject' => [SchemaType::Array, 'deepObject', false, true, ['present'], '`deepObject`'],
    'an object, form and exploded' => [SchemaType::Object, 'form', true, true, ['sometimes'], 'one key per property'],
    'an object, form and not exploded, required' => [SchemaType::Object, 'form', false, true, ['present'], 'one string'],
    'an object, form and not exploded, optional' => [SchemaType::Object, 'form', false, false, ['sometimes'], 'one string'],
    'an object, pipe delimited' => [SchemaType::Object, 'pipeDelimited', false, true, ['sometimes'], '`pipeDelimited`'],
    'an object, space delimited' => [SchemaType::Object, 'spaceDelimited', false, true, ['sometimes'], '`spaceDelimited`'],
]);

// A style or an `explode` the document got wrong is not guessed at. It is a fault in the document, reported in the
// generated file and to the doctor, and the parameter is read as if it were not written: a style OpenAPI does not
// define is read as no style, and an `explode` that is not a boolean as the style's default.
it('reports a malformed style or explode as a fault in the document', function (
    Schema $schema,
    mixed $style,
    mixed $explode,
    bool $required,
    string $name,
    array $rules,
    string $fault,
): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [new QueryParameter($name, $schema, required: $required, style: $style, explode: $explode)],
    ), new RuleSetOptions);

    expect($set->rules)->toBe($rules)
        ->and($set->documentFaults)->toHaveCount(1)
        ->and($set->documentFaults[0])->toContain($fault)
        ->and($set->documentFaults[0])->toContain('that is a fault in the document')
        ->and($set->findings)->toContain($set->documentFaults[0]);
})->with(function (): Generator {
    $object = new Schema(types: [SchemaType::Object]);
    $array = new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::String]));
    $integer = new Schema(types: [SchemaType::Integer]);

    yield 'a number as the style of an object' => [$object, 5, false, false, 'filter', ['filter' => ['sometimes']], '`filter` writes a `style` of `5`'];
    yield 'an unknown style on an object' => [$object, 'bogus', false, false, 'filter', ['filter' => ['sometimes']], '`filter` writes a `style` of `bogus`'];
    yield 'a number as the style of an array' => [$array, 5, false, true, 'tag', ['tag' => ['present']], '`tag` writes a `style` of `5`'];
    yield 'an unknown style on an array' => [$array, 'bogus', false, true, 'tag', ['tag' => ['present']], '`tag` writes a `style` of `bogus`'];
    yield 'a number as the style of an integer' => [$integer, 5, false, true, 'limit', ['limit' => ['required', 'integer', 'numeric']], '`limit` writes a `style` of `5`'];
    yield 'an unknown style on an integer' => [$integer, 'bogus', false, true, 'limit', ['limit' => ['required', 'integer', 'numeric']], '`limit` writes a `style` of `bogus`'];
    // A style no query takes (`simple` is a path and header style) is as wrong as one nobody defined.
    yield 'a style of another location' => [$object, 'simple', false, false, 'filter', ['filter' => ['sometimes']], '`filter` writes a `style` of `simple`'];
    // A required object sent as one string is asked for, but only under a style OpenAPI defines: a malformed one never is.
    yield 'an unknown style on a required object' => [$object, 'bogus', false, true, 'filter', ['filter' => ['sometimes']], '`filter` writes a `style` of `bogus`'];
    yield 'a text explode on a required object' => [$object, 'form', 'yes', true, 'filter', ['filter' => ['sometimes']], '`filter` writes an `explode` of `yes`'];
    // The fault is about the document, so a name no rule is keyed by still gets it, beside its own finding.
    yield 'a name with no key' => [$integer, 5, false, false, 'ids[]', [], '`ids[]` writes a `style` of `5`'];
});

// A name that has no key is left without a rule and says so; the fault is the document's, and comes with it.
it('keeps the finding of a query name with no key beside the fault of its style', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [new QueryParameter('ids[]', new Schema(types: [SchemaType::Integer]), style: 5, explode: false)],
    ), new RuleSetOptions);

    expect($set->rules)->toBe([])
        ->and($set->findings)->toHaveCount(2)
        ->and($set->documentFaults)->toHaveCount(1);
});

// A style OpenAPI defines for a query and a boolean `explode` are never a fault, whatever they are combined with.
it('reports no fault for a style and an explode OpenAPI defines', function (string $style, bool $explode): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [new QueryParameter('filter', new Schema(types: [SchemaType::Object]), style: $style, explode: $explode)],
    ), new RuleSetOptions);

    expect($set->documentFaults)->toBe([]);
})->with([
    ['form', true],
    ['form', false],
    ['spaceDelimited', false],
    ['pipeDelimited', false],
    ['deepObject', true],
    ['deepObject', false],
]);

// The default `form` style with `explode` sends an object as one key per
// property, `?status=a`, and never the parameter's own name, so even its
// presence would refuse a valid request.
it('enforces nothing about an object query parameter, not even its presence', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [new QueryParameter('filter', new Schema(types: [SchemaType::Object]), required: true)],
    ), new RuleSetOptions);

    expect($set->rules)->toBe(['filter' => ['sometimes']])
        ->and(implode('', $set->findings))->toContain('not even its presence');
});

/**
 * The rule set of one query parameter written with `style: deepObject`.
 *
 * @param  list<QueryParameter>  $others  parameters written beside it
 */
function deepObjectRuleSet(Schema $schema, bool $explode, string $name = 'filter', bool $required = false, array $others = [], ?RuleSetOptions $options = null): RuleSet
{
    return RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [new QueryParameter($name, $schema, required: $required, style: 'deepObject', explode: $explode), ...$others],
    ), $options ?? new RuleSetOptions);
}

// A deepObject is read the way PHP parses its brackets, so each property is judged under the key PHP delivers it as,
// as the nested object of a form body is. `explode` says nothing about it: OpenAPI 3.2.0 gives it no effect for this
// style, and the parser reads `explode: false` into a document that never wrote it.
it('builds the rules of a deepObject query parameter', function (
    Schema $schema,
    bool $required,
    string $name,
    array $rules,
    array $queryKeys,
    bool $multipleOf,
    bool $explode,
): void {
    $set = deepObjectRuleSet($schema, $explode, $name, $required);

    expect($set->rules)->toEqual($rules)
        ->and($set->queryKeys)->toBe($queryKeys)
        ->and($set->usesMultipleOf())->toBe($multipleOf)
        ->and($set->unenforced)->toBe([]);
})->with(function (): Generator {
    $integer = new Schema(types: [SchemaType::Integer]);
    $rows = [
        'a required closed object' => [
            new Schema(
                types: [SchemaType::Object],
                properties: [
                    'size' => new Schema(types: [SchemaType::Integer], minimum: 1.0, multipleOf: 5.0),
                    'number' => $integer,
                ],
                required: ['size'],
                additionalProperties: false,
            ),
            true,
            'page',
            [
                'page' => ['present', 'array:size,number', 'required_array_keys:size'],
                'page.size' => ['sometimes', 'integer', 'numeric', 'min:1', new MultipleOf('5')],
                'page.number' => ['sometimes', 'integer', 'numeric'],
            ],
            ['page'],
            true,
        ],
        'an optional open object' => [
            new Schema(types: [SchemaType::Object]),
            false,
            'filter',
            ['filter' => ['sometimes', 'array']],
            ['filter'],
            false,
        ],
        // Not `present`: an empty object can't be written in a query string, so a client with nothing to filter leaves the
        // parameter out, and `present` would refuse the `{}` the schema accepts.
        'a required object that requires no property' => [
            objectSchema(['size' => new Schema(types: [SchemaType::Integer])]),
            true,
            'filter',
            ['filter' => ['sometimes', 'array'], 'filter.size' => ['sometimes', 'integer', 'numeric']],
            ['filter'],
            false,
        ],
        'a nested object' => [
            objectSchema(['created' => objectSchema(['gte' => new Schema(types: [SchemaType::String], format: 'date')])]),
            false,
            'filter',
            [
                'filter' => ['sometimes', 'array'],
                'filter.created' => ['sometimes', 'array'],
                'filter.created.gte' => ['sometimes', 'string', 'date_format:Y-m-d'],
            ],
            ['filter'],
            false,
        ],
        'a map' => [
            new Schema(types: [SchemaType::Object], additionalPropertiesSchema: $integer),
            false,
            'labels',
            ['labels' => ['sometimes', 'array'], 'labels.*' => ['integer', 'numeric']],
            ['labels'],
            false,
        ],
        'a property named with a dot' => [
            objectSchema(['a.b' => $integer]),
            false,
            'filter',
            ['filter' => ['sometimes', 'array'], 'filter.a\.b' => ['sometimes', 'integer', 'numeric']],
            ['filter'],
            false,
        ],
        'a name PHP rewrites' => [
            objectSchema(['size' => $integer]),
            false,
            'user.filter',
            ['user_filter' => ['sometimes', 'array'], 'user_filter.size' => ['sometimes', 'integer', 'numeric']],
            ['user_filter'],
            false,
        ],
    ];

    foreach ([true, false] as $explode) {
        foreach ($rows as $row => $values) {
            yield $row.($explode ? ', exploded' : ', not exploded') => [...$values, $explode];
        }
    }
});

// A required deepObject asks for its presence only when a property is required, since that is the one case where the client has
// something to send. Otherwise the request accepts it left out, and the generated file says why.
it('accepts a required deepObject parameter left out when the schema requires no property', function (bool $explode): void {
    $set = deepObjectRuleSet(objectSchema(['size' => new Schema(types: [SchemaType::Integer])]), $explode, 'filter', true);

    expect($set->rules['filter'][0])->toBe('sometimes')
        ->and($set->information)->toHaveCount(1)
        ->and($set->information[0])->toContain('`filter`')
        ->and($set->information[0])->toContain('left out')
        ->and($set->information[0])->toContain('empty object')
        ->and(array_intersect($set->information, $set->findings))->toBe($set->information)
        ->and($set->unenforced)->toBe([]);
})->with([true, false]);

it('asks for a required deepObject parameter when the schema requires a property', function (bool $explode): void {
    $set = deepObjectRuleSet(
        objectSchema(['size' => new Schema(types: [SchemaType::Integer])], required: ['size']),
        $explode,
        'filter',
        true,
    );

    expect($set->rules['filter'][0])->toBe('present')
        ->and($set->information)->toBe([]);
})->with([true, false]);

// A required name the client cannot send gives it nothing to put in the query string: a `readOnly` property is left out of a
// request, and PHP never delivers a name with brackets under its own name. Such a name does not ask for the parameter either.
it('accepts a required deepObject parameter left out when no required property is one a client sends', function (Schema $schema): void {
    $set = deepObjectRuleSet($schema, false, 'filter', true);

    expect($set->rules['filter'][0])->toBe('sometimes')
        ->and(implode("\n", $set->information))->toContain('`filter` is a required `deepObject` query parameter that requires no property a client sends')
        ->and(implode("\n", $set->information))->toContain('accepts it left out');
})->with([
    'a readOnly one' => [objectSchema(['id' => new Schema(types: [SchemaType::Integer], readOnly: true)], ['id'])],
    'one with brackets' => [objectSchema(['a[b]' => new Schema(types: [SchemaType::String])], ['a[b]'])],
    'a readOnly one and one with brackets' => [objectSchema([
        'id' => new Schema(types: [SchemaType::Integer], readOnly: true),
        'a[b]' => new Schema(types: [SchemaType::String]),
    ], ['id', 'a[b]'])],
]);

it('asks for a required deepObject parameter when one required property is one a client sends', function (): void {
    $set = deepObjectRuleSet(
        objectSchema([
            'id' => new Schema(types: [SchemaType::Integer], readOnly: true),
            'a[b]' => new Schema(types: [SchemaType::String]),
            'size' => new Schema(types: [SchemaType::Integer]),
        ], ['id', 'a[b]', 'size']),
        false,
        'filter',
        true,
    );

    expect($set->rules['filter'])->toBe(['present', 'array', 'required_array_keys:size'])
        ->and(implode("\n", $set->information))->not->toContain('accepts it left out');
});

// A deepObject that shares its key with another query name is not read, as before: one key would hold both values, so
// the build keeps its finding rather than choosing which half of the contract to enforce.
it('keeps today\'s handling for a deepObject parameter that shares its key', function (): void {
    $size = new QueryParameter('page[size]', new Schema(types: [SchemaType::Integer], minimum: 1.0));
    $set = deepObjectRuleSet(objectSchema(['size' => new Schema(types: [SchemaType::Integer])]), false, 'page', true, [$size]);

    expect($set->rules)->toBe(['page' => ['sometimes'], 'page.size' => ['sometimes', 'integer', 'numeric', 'min:1']])
        ->and($set->findings)->toHaveCount(1)
        ->and($set->findings[0])->toContain('`page` is a `query` parameter typed `object`')
        ->and($set->findings[0])->toContain('`page[size]`')
        ->and($set->findings[0])->toContain('not even its presence');

    $appended = deepObjectRuleSet(objectSchema(['size' => new Schema(types: [SchemaType::Integer])]), false, 'ids[]');

    expect($appended->rules)->toBe([])
        ->and(implode('', $appended->findings))->toContain('PHP appends to');

    expect(fn () => RuleSetBuilder::for(operationWithInput(
        method: 'get',
        content: ['application/json' => objectSchema(['page' => new Schema(types: [SchemaType::String])])],
        query: [new QueryParameter('page', objectSchema(['size' => new Schema(types: [SchemaType::Integer])]), style: 'deepObject', explode: false)],
    ), new RuleSetOptions))->toThrow(ConflictingInputException::class, 'both as a property of its request body');
});

// The label of a finding is what the client sends: `filter[active]`, not the `filter.active` rule key. The code a boolean's
// finding hands over reads the key PHP delivers, which a dotted label would rewrite to `filter_active`.
it('labels a deepObject\'s properties the way a client writes them', function (
    Schema $schema,
    string $name,
    string $label,
    ?string $read,
): void {
    $set = deepObjectRuleSet($schema, false, $name);

    expect(implode("\n", $set->findings))->toContain($label);

    if ($read !== null) {
        expect(implode("\n", $set->findings))->toContain($read);
    }
})->with(function (): Generator {
    yield 'a boolean' => [
        objectSchema(['active' => new Schema(types: [SchemaType::Boolean])]),
        'filter',
        '`filter[active]` is a boolean read from a query string',
        "\\Illuminate\\Support\\Arr::has(\$request->query->all(), 'filter.active')",
    ];
    yield 'a boolean under a name PHP rewrites' => [
        objectSchema(['active' => new Schema(types: [SchemaType::Boolean])]),
        'user.filter',
        '`user.filter[active]` is a boolean read from a query string',
        "Arr::has(\$request->query->all(), 'user_filter.active')",
    ];
    yield 'a nested boolean' => [
        objectSchema(['inner' => objectSchema(['active' => new Schema(types: [SchemaType::Boolean])])]),
        'filter',
        '`filter[inner][active]` is a boolean read from a query string',
        "Arr::has(\$request->query->all(), 'filter.inner.active')",
    ];
    yield 'a keyword nothing enforces' => [
        objectSchema(['next' => new Schema(types: [SchemaType::String], format: 'uri-reference')]),
        'filter',
        '`filter[next]`',
        null,
    ];
});

// The same label reaches every place the builder names a property for the information channel, and the `unenforced`
// record the doctor reads, so no sentence about a deepObject names a dotted rule key.
it('labels the information about a deepObject the way a client writes it', function (Schema $schema, string $label): void {
    $set = deepObjectRuleSet($schema, false, 'page');

    expect($set->information)->toHaveCount(1)
        ->and($set->information[0])->toContain($label)
        ->and($set->information[0])->not->toContain('page.')
        ->and(array_intersect($set->information, $set->findings))->toBe($set->information);
})->with(function (): Generator {
    yield 'a required readOnly property' => [
        new Schema(types: [SchemaType::Object], properties: ['ro' => new Schema(types: [SchemaType::String], readOnly: true)], required: ['ro']),
        '`page[ro]`',
    ];
    yield 'a required readOnly property of a nested object' => [
        objectSchema(['inner' => new Schema(types: [SchemaType::Object], properties: ['ro' => new Schema(types: [SchemaType::String], readOnly: true)], required: ['ro'])]),
        '`page[inner][ro]`',
    ];
    yield 'an untyped property' => [
        objectSchema(['any' => new Schema]),
        '`page[any]`',
    ];
    // A deepObject asks for a required name through the parent's `required_array_keys`, so this is the one way a name it
    // does not declare reaches the information channel: `dependentRequired` makes it required beside a name it sends.
    yield 'a nested object whose dependentRequired names a property it does not declare' => [
        objectSchema(['inner' => new Schema(types: [SchemaType::Object], properties: ['a' => new Schema(types: [SchemaType::String])], dependentRequired: ['a' => ['gone']])]),
        '`page[inner]`',
    ];
    yield 'a required readOnly property of a map value' => [
        new Schema(
            types: [SchemaType::Object],
            additionalPropertiesSchema: new Schema(types: [SchemaType::Object], properties: ['ro' => new Schema(types: [SchemaType::String], readOnly: true)], required: ['ro']),
        ),
        '`page[*][ro]`',
    ];
});

// PHP never delivers a name with brackets under its own name (`a[b]` arrives as `a[b`), so no rule can find it: it gets
// none, says so, and the doctor names what the property states. A closed object also stops refusing undeclared keys,
// since `array:` would refuse the key PHP delivers the property under, so the object's own closure is named first.
it('reports a bracketed property name inside a deepObject', function (bool $closed): void {
    $set = deepObjectRuleSet(
        new Schema(
            types: [SchemaType::Object],
            properties: ['a[b]' => new Schema(types: [SchemaType::String]), 'ok' => new Schema(types: [SchemaType::String])],
            required: ['a[b]'],
            additionalProperties: $closed ? false : null,
        ),
        false,
    );

    expect($set->rules)->toBe([
        'filter' => ['sometimes', 'array'],
        'filter.ok' => ['sometimes', 'string'],
    ])
        ->and($set->findings)->toHaveCount(1)
        ->and($set->findings[0])->toContain('`filter[a[b]]`')
        ->and($set->findings[0])->toContain('PHP delivers')
        ->and($set->findings[0])->not->toContain('forbids undeclared keys')
        ->and(str_contains($set->findings[0], 'undeclared keys are not refused'))->toBe($closed)
        ->and($set->unenforced)->toBe([
            ...($closed ? ['additionalProperties' => ['`filter`']] : []),
            'required' => ['`filter[a[b]]`'],
            'type' => ['`filter[a[b]]`'],
        ]);
})->with([
    'an open object' => [false],
    'a closed object' => [true],
]);

// A bracketed property of a deepObject that a trigger asks for is read as a kept dependent would be: not asked when it is
// `readOnly`, and not asked a second time when the object already requires it.
it('records dependentRequired on a bracketed deepObject property only where a kept dependent would be asked', function (array $properties, array $required, array $expected): void {
    $set = deepObjectRuleSet(
        new Schema(
            types: [SchemaType::Object],
            properties: ['ok' => new Schema(types: [SchemaType::String]), ...$properties],
            required: array_values($required),
            dependentRequired: ['ok' => ['a[b]']],
        ),
        false,
    );

    expect($set->unenforced)->toEqual($expected);
})->with([
    'a plain property' => [
        ['a[b]' => new Schema(types: [SchemaType::String])],
        [],
        ['dependentRequired' => ['`filter[a[b]]`'], 'type' => ['`filter[a[b]]`']],
    ],
    'a readOnly property' => [
        ['a[b]' => new Schema(types: [SchemaType::String], readOnly: true)],
        [],
        ['type' => ['`filter[a[b]]`']],
    ],
    'a property the object requires' => [
        ['a[b]' => new Schema(types: [SchemaType::String])],
        ['a[b]'],
        ['required' => ['`filter[a[b]]`'], 'type' => ['`filter[a[b]]`']],
    ],
    'a name no property declares' => [
        [],
        [],
        ['dependentRequired' => ['`filter[a[b]]`']],
    ],
    'a name no property declares, and the object requires' => [
        [],
        ['a[b]'],
        ['required' => ['`filter[a[b]]`']],
    ],
]);

// The guard that spares a map's declared names compares them with the keys PHP delivers, and PHP delivers `a[b]` as `a[b`.
// It cannot spare a name it will never see, so the map's values stay reported rather than refusing a key the contract declares.
it('leaves the values of a deepObject map unvalidated beside a bracketed property name', function (): void {
    $set = deepObjectRuleSet(
        new Schema(
            types: [SchemaType::Object],
            properties: ['a[b]' => new Schema(types: [SchemaType::Integer])],
            additionalPropertiesSchema: new Schema(types: [SchemaType::Integer]),
        ),
        false,
    );

    // The guard's report comes first: it is written before the properties are walked, and `toBe` reads the order.
    expect($set->rules)->toBe(['filter' => ['sometimes', 'array']])
        ->and($set->unenforced)->toBe(['additionalProperties' => ['`filter`'], 'type' => ['`filter[a[b]]`']])
        ->and(implode("\n", $set->findings))->toContain('`filter[a[b]]`')
        ->and(implode("\n", $set->findings))->toContain('cannot tell apart from an undeclared key');
});

// Under `any`, an array inside a deepObject is held at its presence: no reading of how a client writes one
// (`filter[ids][]=1`, `filter[ids]=1,2`) is declared, so no rule about its shape or its items is written, and the finding
// says what is not checked and which key would say it. The doctor names the array and each keyword it states.
it('holds an array inside a deepObject at its presence', function (
    Schema $schema,
    array $rules,
    string $label,
    array $unenforced,
    bool $explode,
): void {
    // `filter` is required exactly when the schema requires a property: a required array keeps `required_array_keys` under `present`.
    $set = deepObjectRuleSet($schema, $explode, 'filter', $schema->required !== [], options: new RuleSetOptions(DeepObjectArrays::Any));

    expect($set->rules)->toEqual($rules)
        ->and($set->unenforced)->toBe($unenforced)
        ->and($set->information)->toBe([])
        ->and($set->findings)->toHaveCount(1)
        ->and($set->findings[0])->toContain($label.' is an array inside a `deepObject`')
        ->and($set->findings[0])->toContain('checked only for its presence, when it is required')
        ->and($set->findings[0])->toContain('`query.deep_object_arrays` is `any`');
})->with(function (): Generator {
    $integers = new Schema(types: [SchemaType::Integer]);
    $array = static fn (Schema $items, ?int $min = null, ?int $max = null, bool $unique = false): Schema => new Schema(types: [SchemaType::Array], items: $items, minItems: $min, maxItems: $max, uniqueItems: $unique);
    $rows = [
        'a property that filter requires' => [
            new Schema(
                types: [SchemaType::Object],
                properties: ['ids' => $array($integers, 1, 3, true)],
                required: ['ids'],
            ),
            ['filter' => ['present', 'array', 'required_array_keys:ids'], 'filter.ids' => ['sometimes']],
            '`filter[ids]`',
            ['type' => ['`filter[ids]`'], 'items' => ['`filter[ids]`'], 'minItems' => ['`filter[ids]`'], 'maxItems' => ['`filter[ids]`'], 'uniqueItems' => ['`filter[ids]`']],
        ],
        'a nested one' => [
            objectSchema(['created' => objectSchema(['ids' => $array($integers, 1)])]),
            ['filter' => ['sometimes', 'array'], 'filter.created' => ['sometimes', 'array'], 'filter.created.ids' => ['sometimes']],
            '`filter[created][ids]`',
            ['type' => ['`filter[created][ids]`'], 'items' => ['`filter[created][ids]`'], 'minItems' => ['`filter[created][ids]`']],
        ],
        'an array of objects' => [
            objectSchema(['rows' => $array(objectSchema(['a' => $integers], ['a']))]),
            ['filter' => ['sometimes', 'array'], 'filter.rows' => ['sometimes']],
            '`filter[rows]`',
            ['type' => ['`filter[rows]`'], 'items' => ['`filter[rows]`']],
        ],
        'a boolean array' => [
            objectSchema(['flags' => $array(new Schema(types: [SchemaType::Boolean]), unique: true)]),
            ['filter' => ['sometimes', 'array'], 'filter.flags' => ['sometimes']],
            '`filter[flags]`',
            ['type' => ['`filter[flags]`'], 'items' => ['`filter[flags]`'], 'uniqueItems' => ['`filter[flags]`']],
        ],
        'the value of a map' => [
            new Schema(types: [SchemaType::Object], additionalPropertiesSchema: $array($integers, max: 2)),
            ['filter' => ['sometimes', 'array'], 'filter.*' => []],
            '`filter[*]`',
            ['type' => ['`filter[*]`'], 'items' => ['`filter[*]`'], 'maxItems' => ['`filter[*]`']],
        ],
        'the value of a map beside a property' => [
            new Schema(types: [SchemaType::Object], properties: ['id' => new Schema(types: [SchemaType::String])], additionalPropertiesSchema: $array($integers)),
            ['filter' => ['sometimes', 'array'], 'filter.id' => ['sometimes', 'string'], 'filter.*' => []],
            '`filter[*]`',
            ['type' => ['`filter[*]`'], 'items' => ['`filter[*]`']],
        ],
    ];

    foreach ([true, false] as $explode) {
        foreach ($rows as $row => $values) {
            yield $row.($explode ? ', exploded' : ', not exploded') => [...$values, $explode];
        }
    }
});

/**
 * An array of the schema, for the rows of the tests below.
 */
function deepObjectArray(Schema $items, ?int $min = null, ?int $max = null, bool $unique = false): Schema
{
    return new Schema(types: [SchemaType::Array], items: $items, minItems: $min, maxItems: $max, uniqueItems: $unique);
}

// The default reading, `brackets`: an array inside a deepObject is a list a client writes with brackets
// (`filter[ids][]=1`, `filter[ids][0]=1`), so it is checked as one, with its bounds and its items. A string where the list
// belongs is refused by `array`, and the generated file says so in one line of information per array, which counts for
// nothing: no finding, nothing unenforced.
it('checks an array inside a deepObject by its brackets', function (
    Schema $schema,
    array $rules,
    array $arrays,
    bool $explode,
): void {
    $set = deepObjectRuleSet($schema, $explode, 'filter', $schema->required !== []);

    expect($set->rules)->toEqual($rules)
        ->and($set->findings)->toBe($set->information)
        ->and($set->information)->toHaveCount(count($arrays))
        ->and($set->unenforced)->toBe([]);

    foreach ($arrays as $position => $label) {
        expect($set->information[$position])->toStartWith($label.' is an array inside a `deepObject` query parameter, read as a list written with brackets');
    }
})->with(function (): Generator {
    $integers = new Schema(types: [SchemaType::Integer]);
    $rows = [
        'a property that filter requires, with its bounds and unique items' => [
            new Schema(
                types: [SchemaType::Object],
                properties: ['ids' => deepObjectArray($integers, 1, 3, true)],
                required: ['ids'],
            ),
            [
                'filter' => ['present', 'array', 'required_array_keys:ids'],
                'filter.ids' => ['sometimes', 'array', 'list', 'min:1', 'max:3'],
                'filter.ids.*' => ['integer', 'numeric', 'distinct'],
            ],
            ['`filter[ids]`'],
        ],
        'a nested one' => [
            objectSchema(['created' => objectSchema(['ids' => deepObjectArray($integers, 1)])]),
            [
                'filter' => ['sometimes', 'array'],
                'filter.created' => ['sometimes', 'array'],
                'filter.created.ids' => ['sometimes', 'array', 'list', 'min:1'],
                'filter.created.ids.*' => ['integer', 'numeric'],
            ],
            ['`filter[created][ids]`'],
        ],
        'an array of objects' => [
            objectSchema(['rows' => deepObjectArray(objectSchema(['a' => $integers], ['a']))]),
            [
                'filter' => ['sometimes', 'array'],
                'filter.rows' => ['sometimes', 'array', 'list'],
                'filter.rows.*' => ['array', 'required_array_keys:a'],
                'filter.rows.*.a' => ['sometimes', 'integer', 'numeric'],
            ],
            ['`filter[rows]`'],
        ],
        'the value of a map' => [
            new Schema(types: [SchemaType::Object], additionalPropertiesSchema: deepObjectArray($integers, max: 2)),
            [
                'filter' => ['sometimes', 'array'],
                'filter.*' => ['array', 'list', 'max:2'],
                'filter.*.*' => ['integer', 'numeric'],
            ],
            ['`filter[*]`'],
        ],
        'an array of arrays' => [
            objectSchema(['m' => deepObjectArray(deepObjectArray($integers))]),
            [
                'filter' => ['sometimes', 'array'],
                'filter.m' => ['sometimes', 'array', 'list'],
                'filter.m.*' => ['array', 'list'],
                'filter.m.*.*' => ['integer', 'numeric'],
            ],
            ['`filter[m]`'],
        ],
    ];

    foreach ([true, false] as $explode) {
        foreach ($rows as $row => $values) {
            yield $row.($explode ? ', exploded' : ', not exploded') => [...$values, $explode];
        }
    }
});

// The reading is the package's default, so the generated file names it with the key that changes it: a client that writes
// `?filter[ids]=1,2` is refused by the default, and nothing in the contract explains it. The line is information, so it
// counts for nothing, and `any` already names the key in its finding.
it('names the reading of an array inside a deepObject and the key that changes it', function (
    DeepObjectArrays $reading,
    string $line,
): void {
    $ids = new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Integer]));
    $set = deepObjectRuleSet(objectSchema(['ids' => $ids]), false, options: new RuleSetOptions($reading));

    expect($set->information)->toBe([$line])
        ->and($set->findings)->toBe([$line]);
})->with([
    'brackets' => [
        DeepObjectArrays::Brackets,
        '`filter[ids]` is an array inside a `deepObject` query parameter, read as a list written with brackets '
            .'(`?filter[ids][]=1`), since `query.deep_object_arrays` is `brackets`: `?filter[ids]=1,2` is refused. '
            .'Set it to `comma` or `any` if your clients write it otherwise.',
    ],
    'comma' => [
        DeepObjectArrays::Comma,
        '`filter[ids]` is an array inside a `deepObject` query parameter, read as a comma list (`?filter[ids]=1,2`) '
            .'or a list written with brackets, since `query.deep_object_arrays` is `comma`: an item cannot hold a comma. '
            .'Set it to `brackets` or `any` if your clients write it otherwise.',
    ],
]);

it('says nothing more about an array inside a deepObject when the reading is any', function (): void {
    $ids = new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Integer]));
    $set = deepObjectRuleSet(objectSchema(['ids' => $ids]), false, options: new RuleSetOptions(DeepObjectArrays::Any));

    expect($set->information)->toBe([])
        ->and($set->findings)->toHaveCount(1)
        ->and($set->findings[0])->toContain('`query.deep_object_arrays` is `any`');
});

it('names no reading for an array of a JSON body or of a form body', function (): void {
    $tags = new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Integer]));
    $json = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(['tags' => $tags])]), new RuleSetOptions);
    $form = RuleSetBuilder::for(operationWithInput(content: ['application/x-www-form-urlencoded' => objectSchema(['tags' => $tags])], bodyRequired: false), new RuleSetOptions);

    expect($json->information)->toBe([])
        ->and($form->information)->toBe([]);
});

// Under `comma`, the rules are `brackets`' own: the request splits the string into the list before it validates, and
// the rule set says which keys it splits, by the steps of the key as the query string delivers it. A map's wildcard is
// guarded by the declared names, as the map's own rules are, so a declared string beside it is never split.
it('records the comma lists of a deepObject', function (Schema $schema, array $lists, string $name): void {
    $set = deepObjectRuleSet($schema, false, $name, options: new RuleSetOptions(DeepObjectArrays::Comma));
    $brackets = deepObjectRuleSet($schema, false, $name);

    expect($set->commaLists)->toBe($lists)
        ->and($set->rules)->toEqual($brackets->rules)
        ->and(array_values(array_filter($set->findings, fn (string $line): bool => ! str_contains($line, 'is an array inside a `deepObject`'))))
        ->toBe(array_values(array_filter($brackets->findings, fn (string $line): bool => ! str_contains($line, 'is an array inside a `deepObject`'))))
        ->and($brackets->commaLists)->toBe([])
        ->and(deepObjectRuleSet($schema, false, $name, options: new RuleSetOptions(DeepObjectArrays::Any))->commaLists)->toBe([]);
})->with(function (): Generator {
    $integers = new Schema(types: [SchemaType::Integer]);

    yield 'a property' => [
        objectSchema(['ids' => deepObjectArray($integers, 1, 3, true)], ['ids']),
        [['steps' => ['filter', 'ids']]],
        'filter',
    ];
    yield 'a nested one' => [
        objectSchema(['created' => objectSchema(['ids' => deepObjectArray($integers)])]),
        [['steps' => ['filter', 'created', 'ids']]],
        'filter',
    ];
    yield 'the value of a map beside a declared property' => [
        new Schema(
            types: [SchemaType::Object],
            properties: ['id' => new Schema(types: [SchemaType::String])],
            additionalPropertiesSchema: deepObjectArray($integers),
        ),
        [['steps' => ['filter', '*'], 'spared' => [1 => ['id']]]],
        'filter',
    ];
    yield 'the value of a map alone' => [
        new Schema(types: [SchemaType::Object], additionalPropertiesSchema: deepObjectArray($integers, max: 2)),
        [['steps' => ['filter', '*']]],
        'filter',
    ];
    yield 'a list inside the objects of a list' => [
        objectSchema(['rows' => deepObjectArray(objectSchema(['tags' => deepObjectArray(new Schema(types: [SchemaType::String]))]))]),
        [['steps' => ['filter', 'rows']], ['steps' => ['filter', 'rows', '*', 'tags']]],
        'filter',
    ];
    yield 'an array of arrays' => [
        objectSchema(['m' => deepObjectArray(deepObjectArray($integers))]),
        [['steps' => ['filter', 'm']], ['steps' => ['filter', 'm', '*']]],
        'filter',
    ];
    yield 'a property named with a dot' => [
        objectSchema(['a.b' => deepObjectArray($integers)]),
        [['steps' => ['filter', 'a.b']]],
        'filter',
    ];
    yield 'a parameter whose name PHP rewrites' => [
        objectSchema(['ids' => deepObjectArray($integers)]),
        [['steps' => ['user_filter', 'ids']]],
        'user.filter',
    ];
});

// The split is the query string's alone: a JSON body keeps its array, and a form body a list, as they are sent, so the
// request has nothing to prepare for them.
it('records no comma list for an array of a JSON body or of a form body', function (string $mediaType): void {
    $integers = new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Integer]));
    $set = RuleSetBuilder::for(operationWithInput(
        content: [$mediaType => objectSchema(['ids' => $integers, 'nested' => objectSchema(['ids' => $integers])])],
    ), new RuleSetOptions(DeepObjectArrays::Comma));

    expect($set->rules)->toHaveKey('ids.*')
        ->and($set->commaLists)->toBe([]);
})->with([
    'application/json',
    'application/x-www-form-urlencoded',
]);

// An item is labeled the way a client writes it, `filter[links][]`, with the bracket inside the backticks, in every
// finding about it. A text boolean item hands over the read of the whole list, since `validated('filter.flags.0')` is the
// first item only, and a deeper one says each value is the string as sent.
it('labels an item of an array inside a deepObject the way a client writes it', function (): void {
    $links = deepObjectRuleSet(
        objectSchema(['links' => deepObjectArray(new Schema(types: [SchemaType::String], format: 'uri-reference'))]),
        false,
    );
    $flags = deepObjectRuleSet(objectSchema(['flags' => deepObjectArray(new Schema(types: [SchemaType::Boolean]))]), false);

    expect($links->unenforced)->toBe(['format' => ['`filter[links][]`']])
        ->and($flags->findings)->toHaveCount(2)
        ->and($flags->findings[1])->toStartWith('`filter[flags][]` is a boolean read from a query string')
        ->and($flags->findings[1])->toContain("`validated('filter.flags')` holds the strings as sent")
        ->and($flags->findings[1])->toContain('`array_map(static fn (mixed $value): bool => filter_var($value, FILTER_VALIDATE_BOOL), (array) $request->validated(\'filter.flags\', []))`')
        ->and($flags->findings[1])->not->toContain('filter.flags.0');
});

it('says each value of a boolean item deeper than a plain list is the string as sent', function (Schema $schema, string $label): void {
    $set = deepObjectRuleSet($schema, false);

    expect($set->findings)->toHaveCount(2)
        ->and($set->findings[1])->toStartWith($label.' is a boolean read from a query string')
        ->and($set->findings[1])->toContain('read each value with `filter_var($value, FILTER_VALIDATE_BOOL)`')
        ->and($set->findings[1])->not->toContain('$request->validated(');
})->with(function (): Generator {
    $boolean = new Schema(types: [SchemaType::Boolean]);

    yield 'a property of the objects of a list' => [
        objectSchema(['rows' => deepObjectArray(objectSchema(['on' => $boolean]))]),
        '`filter[rows][][on]`',
    ];
    yield 'a map of boolean lists' => [
        new Schema(types: [SchemaType::Object], additionalPropertiesSchema: deepObjectArray($boolean)),
        '`filter[*][]`',
    ];
    yield 'a list of boolean lists' => [
        objectSchema(['m' => deepObjectArray(deepObjectArray($boolean))]),
        '`filter[m][][]`',
    ];
});

// The item label is the query string's own. A form body keeps its label, and its finding.
it('keeps the label of a list of booleans in a form body', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/x-www-form-urlencoded' => objectSchema(['tags' => deepObjectArray(new Schema(types: [SchemaType::Boolean]))])],
    ), new RuleSetOptions);

    expect(implode("\n", $set->findings))->toContain('`tags`[] is a boolean read from a form body');
});

// A walk that passes the ceiling is run again at lower depths, and every run has to read the array as the first did.
it('keeps the configured reading when the walk lowers its depth', function (DeepObjectArrays $reading, array $ids, bool $held): void {
    $set = RuleSetBuilder::for(fixtureOperation('recursion-ceiling-deep-object.yaml', 'createTree'), new RuleSetOptions($reading));
    $findings = implode("\n", $set->findings);

    expect($set->rules['left.left.left.left.left.left.left'])->toBe(['sometimes', 'array'])
        ->and($set->rules['left.left.left.left.left.left.left.left'])->toBe(['missing'])
        ->and(array_intersect_key($set->rules, array_flip(['filter.ids', 'filter.ids.*'])))->toBe($ids)
        ->and(str_contains($findings, 'since `query.deep_object_arrays` is `any`'))->toBe($held)
        ->and($findings)->toContain('ceiling');
})->with(function (): Generator {
    yield 'any' => [DeepObjectArrays::Any, ['filter.ids' => ['sometimes']], true];
    yield 'brackets' => [
        DeepObjectArrays::Brackets,
        ['filter.ids' => ['sometimes', 'array', 'list', 'min:1'], 'filter.ids.*' => ['integer', 'numeric']],
        false,
    ];
    yield 'comma' => [
        DeepObjectArrays::Comma,
        ['filter.ids' => ['sometimes', 'array', 'list', 'min:1'], 'filter.ids.*' => ['integer', 'numeric']],
        false,
    ];
});

// An empty list has no form with brackets: PHP's `http_build_query()` writes nothing for it, and `filter[ids][]=` is one
// empty item. So a required array whose schema accepts `[]` is accepted left out in a deepObject, as a required object that
// requires nothing a client sends is. `minItems` of 1 or more is a list that can be written, so it stays required. Only the
// query string reads it so: a body writes `[]`, and a form body keeps its own rule.
it('accepts a required array that may be empty left out under brackets', function (): void {
    $ids = new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Integer]));
    $set = deepObjectRuleSet(objectSchema(['ids' => $ids, 'a' => new Schema(types: [SchemaType::String])], ['ids']), false);

    expect($set->rules['filter'])->toBe(['sometimes', 'array'])
        ->and($set->rules['filter.ids'])->toBe(['sometimes', 'array', 'list'])
        ->and($set->findings)->toBe($set->information)
        ->and($set->unenforced)->toBe([])
        ->and($set->information)->toHaveCount(2)
        ->and($set->information[0])->toStartWith('`filter[ids]` is required and its schema accepts an empty list')
        ->and($set->information[0])->toContain('`http_build_query()` writes nothing for it')
        ->and($set->information[1])->toStartWith('`filter[ids]` is an array inside a `deepObject` query parameter');
});

// `dependentRequired` makes a name required once its trigger is sent, so the same empty list is the same case: a client with
// `{a: 1, ids: []}` can only send `?filter[a]=1`. A list that must hold an item stays asked for, and so does one under `any`
// or `comma`, which can write it empty.
it('accepts a dependent array that may be empty left out under brackets', function (
    ?int $minItems,
    DeepObjectArrays $reading,
    array $idsRules,
    int $information,
): void {
    $ids = new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Integer]), minItems: $minItems);
    $filter = new Schema(
        types: [SchemaType::Object],
        properties: ['a' => new Schema(types: [SchemaType::Integer]), 'ids' => $ids],
        dependentRequired: ['a' => ['ids']],
    );
    $set = deepObjectRuleSet($filter, false, options: new RuleSetOptions($reading));

    expect($set->rules['filter.ids'])->toBe($idsRules)
        ->and(array_values(array_filter($set->information, fn (string $line): bool => str_contains($line, 'accepts an empty list'))))->toHaveCount($information);
})->with([
    'no minItems, brackets' => [null, DeepObjectArrays::Brackets, ['sometimes', 'array', 'list'], 1],
    'minItems 0, brackets' => [0, DeepObjectArrays::Brackets, ['sometimes', 'array', 'list', 'min:0'], 1],
    'minItems 1, brackets' => [1, DeepObjectArrays::Brackets, ['present_with:filter.a', 'array', 'list', 'min:1'], 0],
    'no minItems, comma' => [null, DeepObjectArrays::Comma, ['present_with:filter.a', 'array', 'list'], 0],
    'no minItems, any' => [null, DeepObjectArrays::Any, ['present_with:filter.a'], 0],
]);

it('keeps a dependent array that may be empty required outside the query string', function (): void {
    $ids = new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Integer]));
    $filter = new Schema(
        types: [SchemaType::Object],
        properties: ['a' => new Schema(types: [SchemaType::Integer]), 'ids' => $ids],
        dependentRequired: ['a' => ['ids']],
    );
    $json = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(['filter' => $filter])]), new RuleSetOptions);

    expect($json->rules['filter.ids'])->toBe(['present_with:filter.a', 'array', 'list'])
        ->and($json->information)->toBe([]);
});

it('keeps a required array that cannot be empty required under brackets', function (): void {
    $ids = new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Integer]), minItems: 1);
    $set = deepObjectRuleSet(objectSchema(['ids' => $ids], ['ids']), false, required: true);

    expect($set->rules['filter'])->toBe(['present', 'array', 'required_array_keys:ids'])
        ->and(implode("\n", $set->information))->not->toContain('accepts an empty list');
});

it('keeps a required array that may be empty required when the reading is any', function (): void {
    $ids = new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Integer]));
    $set = deepObjectRuleSet(objectSchema(['ids' => $ids], ['ids']), false, required: true, options: new RuleSetOptions(DeepObjectArrays::Any));

    expect($set->rules['filter'])->toBe(['present', 'array', 'required_array_keys:ids'])
        ->and($set->information)->toBe([]);
});

// The parameter itself is the same case one level up, as for a required object that requires nothing a client sends: a
// required `filter` whose only required property is an array that may be empty requires nothing a client can write, so it
// may be left out, and the note says why.
it('accepts a required deepObject whose only required property is an array that may be empty', function (): void {
    $ids = new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Integer]));
    $set = deepObjectRuleSet(objectSchema(['ids' => $ids], ['ids']), false, required: true);

    expect($set->rules['filter'])->toBe(['sometimes', 'array'])
        ->and($set->information)->toHaveCount(3)
        ->and($set->information[0])->toContain('`filter` is a required `deepObject` query parameter that requires no property a client sends')
        ->and($set->information[1])->toStartWith('`filter[ids]` is required and its schema accepts an empty list')
        ->and($set->information[2])->toStartWith('`filter[ids]` is an array inside a `deepObject` query parameter');
});

// The control rows: the same required, possibly empty array in a JSON body and in a form body keeps the rule it has, since
// a JSON body writes `[]` and a form body's reading is its own.
it('keeps required_array_keys for an array that may be empty outside the query string', function (): void {
    $tags = new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Integer]));
    $nested = objectSchema(['o' => objectSchema(['tags' => $tags], ['tags'])], ['o']);
    $json = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $nested]), new RuleSetOptions);
    $form = RuleSetBuilder::for(operationWithInput(content: ['application/x-www-form-urlencoded' => $nested]), new RuleSetOptions);
    $root = RuleSetBuilder::for(operationWithInput(content: ['application/x-www-form-urlencoded' => objectSchema(['tags' => $tags], ['tags'])]), new RuleSetOptions);

    expect($json->rules['o'])->toBe(['present', 'array', 'required_array_keys:tags'])
        ->and($form->rules['o'])->toBe(['present', 'array', 'required_array_keys:tags'])
        ->and($root->rules['tags'])->toBe(['present', 'array', 'list'])
        ->and($json->information)->toBe([])
        ->and($form->information)->toBe([]);
});

it('merges the body and the query into one rule set, body first', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['email' => new Schema(types: [SchemaType::String])])],
        query: [new QueryParameter('notify', new Schema(types: [SchemaType::Boolean]))],
    ), new RuleSetOptions);

    expect(array_keys($set->rules))->toBe(['email', 'notify']);
});

// The emitted request reads exactly these keys from the query string, so the list
// is the parameters that have a rule, by the key each arrives under.
it('names the query parameters that have a rule', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['email' => new Schema(types: [SchemaType::String])])],
        query: [
            new QueryParameter('notify', new Schema(types: [SchemaType::Boolean])),
            new QueryParameter('tag', new Schema(types: [SchemaType::Array]), required: true),
            new QueryParameter('filter', new Schema(types: [SchemaType::Object])),
            new QueryParameter('page*', new Schema(types: [SchemaType::Integer])),
        ],
    ), new RuleSetOptions);

    expect($set->queryKeys)->toBe(['notify', 'tag', 'filter']);
});

it('names no query parameter for an operation that declares none', function (): void {
    expect(RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['email' => new Schema(types: [SchemaType::String])])],
    ), new RuleSetOptions)->queryKeys)->toBe([]);
});

// --- What is refused rather than guessed at ---

it('refuses a name declared by both the body and a query parameter', function (): void {
    expect(fn () => RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['page' => new Schema(types: [SchemaType::String])])],
        query: [new QueryParameter('page', new Schema(types: [SchemaType::Integer]))],
    ), new RuleSetOptions))->toThrow(ConflictingInputException::class, 'both as a property of its request body');
});

// The generated request reads a `query` key from the query string and drops the body's copy, so that is what the message
// says the request does, not that the query parameter is the one dropped.
it('says the request drops the body\'s copy of a name declared by both', function (): void {
    expect(fn () => RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['page' => new Schema(types: [SchemaType::String])])],
        query: [new QueryParameter('page', new Schema(types: [SchemaType::Integer]))],
    ), new RuleSetOptions))->toThrow(ConflictingInputException::class, 'reads that key from the query string and drops the body\'s copy');
});

// `validationData()` reads a `query` key from the query string and drops it from the body, so a name the body writes
// and a `query` parameter of that name are one key whether or not the body's name got a rule of its own. The build
// would be choosing which half of the contract to enforce. Such a name is not always a property, so the message says
// what the body does write, and what the request does with the two copies.
it('refuses a query parameter that shares its name with a name the body writes, with a rule of its own or without', function (Closure $operation): void {
    expect(fn () => RuleSetBuilder::for($operation(), new RuleSetOptions))->toThrow(
        ConflictingInputException::class,
        'declares "token" as a `query` parameter, and its request body writes the same name without declaring a property of that name',
    );

    expect(fn () => RuleSetBuilder::for($operation(), new RuleSetOptions))->toThrow(
        ConflictingInputException::class,
        'reads that key from the query string and drops the body\'s copy',
    );
})->with([
    'an optional JSON body that requires it without declaring it' => [fn (): Operation => operationWithInput(
        content: ['application/json' => new Schema(types: [SchemaType::Object], required: ['token'])],
        bodyRequired: false,
        query: [new QueryParameter('token', new Schema(types: [SchemaType::String]))],
    )],
    'a JSON body that may be null and requires it without declaring it' => [fn (): Operation => operationWithInput(
        content: ['application/json' => new Schema(types: [SchemaType::Object, SchemaType::Null], required: ['token'])],
        query: [new QueryParameter('token', new Schema(types: [SchemaType::String]))],
    )],
    'an optional map body that requires it' => [fn (): Operation => operationWithInput(
        content: ['application/json' => new Schema(
            types: [SchemaType::Object],
            required: ['token'],
            additionalPropertiesSchema: new Schema(types: [SchemaType::Integer]),
        )],
        bodyRequired: false,
        query: [new QueryParameter('token', new Schema(types: [SchemaType::String]))],
    )],
    'an allOf branch that requires it, in an optional body' => [fn (): Operation => operationWithInput(
        content: ['application/json' => new Schema(allOf: [
            new Schema(types: [SchemaType::Object]),
            new Schema(required: ['token']),
        ])],
        bodyRequired: false,
        query: [new QueryParameter('token', new Schema(types: [SchemaType::String]))],
    )],
    'a PATCH, whose required list is read as partial by default' => [fn (): Operation => operationWithInput(
        method: 'patch',
        content: ['application/json' => objectSchema(['name' => new Schema(types: [SchemaType::String])], ['token'])],
        query: [new QueryParameter('token', new Schema(types: [SchemaType::String]))],
    )],
    'an optional form body that requires it without declaring it' => [fn (): Operation => operationWithInput(
        content: ['application/x-www-form-urlencoded' => new Schema(types: [SchemaType::Object], required: ['token'])],
        bodyRequired: false,
        query: [new QueryParameter('token', new Schema(types: [SchemaType::String]))],
    )],
    'a dependentRequired name the body does not declare' => [fn (): Operation => operationWithInput(
        content: ['application/json' => new Schema(
            types: [SchemaType::Object],
            properties: ['name' => new Schema(types: [SchemaType::String])],
            dependentRequired: ['token' => ['name']],
        )],
        query: [new QueryParameter('token', new Schema(types: [SchemaType::String]))],
    )],
    'a deepObject parameter beside an optional body that requires its name' => [fn (): Operation => operationWithInput(
        content: ['application/json' => new Schema(types: [SchemaType::Object], required: ['token'])],
        bodyRequired: false,
        query: [new QueryParameter('token', new Schema(types: [SchemaType::Object]), style: 'deepObject')],
    )],
    'a required JSON body that requires it without declaring it (a control, refused already)' => [fn (): Operation => operationWithInput(
        content: ['application/json' => new Schema(types: [SchemaType::Object], required: ['token'])],
        query: [new QueryParameter('token', new Schema(types: [SchemaType::String]))],
    )],
]);

// The refusal reads the names the schema writes at the top, as written. A key the body does not write (an open map's),
// a name nested below another, a JSON property that happens to carry brackets, and a body that is not an object leave
// the query string's key alone, as before.
it('still builds a query parameter named like a key an open map body does not write, with its finding', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => new Schema(types: [SchemaType::Object])],
        query: [new QueryParameter('token', new Schema(types: [SchemaType::String]))],
    ), new RuleSetOptions);

    expect($set->queryKeys)->toBe(['token'])
        ->and(implode("\n", $set->information))->toContain('A body key named `token` is not');
});

it('still builds a query parameter named like a key the body does not write', function (Closure $operation): void {
    expect(RuleSetBuilder::for($operation(), new RuleSetOptions)->queryKeys)->toBe(['token']);
})->with([
    'a name the body nests below another one' => [fn (): Operation => operationWithInput(
        content: ['application/json' => objectSchema(['address' => new Schema(types: [SchemaType::Object], required: ['token'])])],
        query: [new QueryParameter('token', new Schema(types: [SchemaType::String]))],
    )],
    'a body whose root is not an object' => [fn (): Operation => operationWithInput(
        content: ['application/json' => new Schema(types: [SchemaType::Array], required: ['token'])],
        query: [new QueryParameter('token', new Schema(types: [SchemaType::String]))],
    )],
    'a typeless body that names no properties' => [fn (): Operation => operationWithInput(
        content: ['application/json' => new Schema(required: ['token'])],
        query: [new QueryParameter('token', new Schema(types: [SchemaType::String]))],
    )],
]);

it('still builds a query parameter named like a key the body does not write, when a JSON property is written with brackets', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['page[size]' => new Schema(types: [SchemaType::Integer])])],
        query: [new QueryParameter('page', new Schema(types: [SchemaType::Integer]))],
    ), new RuleSetOptions);

    expect($set->queryKeys)->toBe(['page']);
});

// A `query` parameter is merged into the data the body is validated against, so a key of the body's own
// failures that is its name would answer for both. A name PHP rewrites is validated under the key it is delivered
// as, and that is the one compared (`" body"` is `body`, and `body[x]` is `body.x`, a key apart).
it('answers on a root key no query parameter has either', function (string $name, string $rootKey): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['title' => new Schema(types: [SchemaType::String])])],
        query: [new QueryParameter($name, new Schema(types: [SchemaType::String]), required: true)],
    ), new RuleSetOptions);

    expect($set->rootKey)->toBe($rootKey);
})->with([
    'a name equal to it' => ['body', '_body'],
    'a name PHP delivers as it' => [' body', '_body'],
    'a name delivered below it' => ['body[x]', 'body'],
    'a name delivered under no key' => ['[x]', 'body'],
]);

// A form delivers `page[size]` below `page` and `user.name` as `user_name`, so a query parameter
// with that name is the same key to Laravel, and validationData() drops the body's copy of it.
it('refuses a query parameter named like the key a form delivers a body name under', function (array $media, string $body, string $query, string $delivered): void {
    $schema = objectSchema([$body => new Schema(types: [SchemaType::Integer])], [$body]);
    $build = fn () => RuleSetBuilder::for(operationWithInput(
        content: array_fill_keys($media, $schema),
        query: [new QueryParameter($query, new Schema(types: [SchemaType::Integer]))],
    ), new RuleSetOptions);

    expect($build)->toThrow(ConflictingInputException::class, sprintf(
        'declares "%s" as a property of its request body, which a form delivers under the key "%s", and "%s" as a `query` parameter',
        $body,
        $delivered,
        $query,
    ));
})->with([
    'a bracketed name, form only' => [['application/x-www-form-urlencoded'], 'page[size]', 'page', 'page'],
    'a dotted name, form only' => [['multipart/form-data'], 'user.name', 'user_name', 'user_name'],
    'a dotted name, JSON and form' => [['application/json', 'multipart/form-data'], 'user.name', 'user_name', 'user_name'],
]);

it('leaves a dotted body name beside a query parameter alone when the body is JSON only', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['user.name' => new Schema(types: [SchemaType::String])])],
        query: [new QueryParameter('user_name', new Schema(types: [SchemaType::String]))],
    ), new RuleSetOptions);

    expect(array_keys($set->rules))->toBe(['user\\.name', 'user_name']);
});

it('refuses two read media types describing two different shapes', function (): void {
    expect(fn () => RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => objectSchema(['a' => new Schema(types: [SchemaType::String])]),
        'multipart/form-data' => objectSchema(['b' => new Schema(types: [SchemaType::String])]),
    ]), new RuleSetOptions))->toThrow(ConflictingInputException::class, 'cannot hold two rule sets');
});

// The comparison is strict: `==` called `null` and `0`, `null` and `false`, `[0]` and `[false]` equal, so a
// constraint written on one media type only was dropped for the other. They are two schemas, and two rule sets.
it('refuses two read media types whose shapes differ only by a value loose equality would forgive', function (Schema $one, Schema $other): void {
    expect(fn () => RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => objectSchema(['a' => $one]),
        'multipart/form-data' => objectSchema(['a' => $other]),
    ]), new RuleSetOptions))->toThrow(ConflictingInputException::class, 'cannot hold two rule sets');
})->with([
    'minimum: 0 on one side' => [
        new Schema(types: [SchemaType::Integer], minimum: 0),
        new Schema(types: [SchemaType::Integer]),
    ],
    'minLength: 0 on one side' => [
        new Schema(types: [SchemaType::String], minLength: 0),
        new Schema(types: [SchemaType::String]),
    ],
    'additionalProperties: false on one side' => [
        new Schema(types: [SchemaType::Object], additionalProperties: false),
        new Schema(types: [SchemaType::Object]),
    ],
    'enum [0] against [false]' => [
        new Schema(enum: [0]),
        new Schema(enum: [false]),
    ],
]);

// Two media types over one schema are not a conflict, and comparing by identity
// rather than by value would have made them one: nothing guarantees a `$ref`
// reaches two media types as the same object.
it('accepts two read media types describing one shape', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => objectSchema(['a' => new Schema(types: [SchemaType::String])]),
        'multipart/form-data' => objectSchema(['a' => new Schema(types: [SchemaType::String])]),
    ]), new RuleSetOptions);

    expect($set->rules)->toBe(['a' => ['sometimes', 'string']])
        ->and(implode('', $set->findings))->toContain('over one schema');
});

// An ignored keyword is written at a position, and two media types writing the
// same shape inline write it at two. The position is what the doctor reports and
// no rule is built from it, so it is not a difference between the two shapes.
it('accepts two read media types whose shapes differ only in where an ignored keyword is written', function (): void {
    $at = static fn (string $media): Schema => objectSchema([
        'a' => new Schema(types: [SchemaType::String], ignored: ['default' => '#/'.$media.'/properties/a/default']),
    ]);

    $set = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $at('json'),
        'multipart/form-data' => $at('multipart'),
    ]), new RuleSetOptions);

    expect($set->rules)->toBe(['a' => ['sometimes', 'string']]);
});

// Beside a media type the package reads, the generated request judges the body in one it does not by that media
// type's rules on an empty body, so the finding says what a client of it meets; alone, there is nothing to judge.
it('says what a body in an unread media type is judged by when a read one is declared', function (): void {
    $beside = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => objectSchema(['a' => new Schema(types: [SchemaType::String])], ['a']),
        'application/xml' => objectSchema(['a' => new Schema(types: [SchemaType::String])], ['a']),
    ]), new RuleSetOptions);
    $alone = RuleSetBuilder::for(operationWithInput(content: [
        'application/xml' => objectSchema(['a' => new Schema(types: [SchemaType::String])], ['a']),
    ]), new RuleSetOptions);

    expect(implode(' ', $beside->findings))->toContain('judged by the rules of `application/json` on an empty body')
        ->and(implode(' ', $beside->findings))->toContain('a field the schema requires answers `422`')
        ->and(implode(' ', $alone->findings))->not->toContain('on an empty body');
});

// Reported rather than refused: refusing the whole build over a media type this
// package does not serve would turn away an operation whose other half is fine.
it('reports a media type it does not read rather than refusing it', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/xml' => objectSchema(['a' => new Schema(types: [SchemaType::String])])],
        query: [new QueryParameter('page', new Schema(types: [SchemaType::Integer]))],
    ), new RuleSetOptions);

    expect($set->rules)->toBe(['page' => ['sometimes', 'integer', 'numeric']])
        ->and(implode('', $set->findings))->toContain('`application/xml`, which this package does not read');
});

// --- A JSON merge patch (RFC 7396) is a partial document, whatever the method ---

/**
 * The required-list sentence a merge patch read alone writes.
 */
const MERGE_PATCH_SENTENCE = 'The body is a JSON merge patch (`application/merge-patch+json`, RFC 7396), so the schema\'s required list';

/**
 * A body of two strings, `name` required, that a merge patch (and a JSON body) may carry.
 */
function namedBody(): Schema
{
    return objectSchema(
        ['name' => new Schema(types: [SchemaType::String]), 'age' => new Schema(types: [SchemaType::Integer])],
        ['name'],
    );
}

it('reads the required list of a merge patch as empty, on every method', function (string $method): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: $method,
        content: ['application/merge-patch+json' => namedBody()],
    ), new RuleSetOptions);

    expect($set->rules)->toEqual([
        'name' => ['sometimes', 'string'],
        'age' => ['sometimes', new WholeNumber, 'numeric'],
    ])
        ->and(implode(' ', $set->information))->toContain(MERGE_PATCH_SENTENCE.' (`name`) is read as empty here')
        ->and($set->unenforced)->not->toHaveKey('content')
        ->and($set->leavesUnenforced())->toBeFalse()
        ->and($set->partialBody)->toBeTrue()
        ->and(implode(' ', $set->findings))->not->toContain('A `PUT` whose schema')
        ->and(implode(' ', $set->findings))->not->toContain('A `PATCH` is a partial update');
})->with(['patch' => 'patch', 'put' => 'put', 'post' => 'post']);

it('reads a merge patch beside application/json as one partial JSON body on a PATCH', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: [
            'application/json' => objectSchema(['done' => new Schema(types: [SchemaType::Boolean])], ['done']),
            'application/merge-patch+json' => objectSchema(['done' => new Schema(types: [SchemaType::Boolean])], ['done']),
        ],
    ), new RuleSetOptions);
    $information = implode(' ', $set->information);

    expect($set->rules)->toBe(['done' => ['sometimes', 'boolean:strict']])
        ->and($set->unenforced)->toBe([])
        ->and($information)->toContain('The body declares `application/json` and `application/merge-patch+json` over one schema')
        ->and($information)->toContain('A `PATCH` is a partial update')
        ->and($information)->not->toContain('JSON merge patch')
        ->and($set->partialBody)->toBeTrue();
});

it('counts a merge patch held to the list a POST reads as written beside application/json', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'post',
        content: [
            'application/json' => namedBody(),
            'application/merge-patch+json' => namedBody(),
        ],
    ), new RuleSetOptions);
    $gap = array_values(array_filter($set->findings, static fn (string $line): bool => str_contains($line, 'one rule set cannot read')));

    expect($set->rules['name'])->toBe(['present', 'string'])
        ->and($gap)->toHaveCount(1)
        ->and($gap[0])->toContain('A JSON merge patch (RFC 7396) may leave out any property')
        ->and($set->unenforced)->toBe(['stricterRequired' => ['`name`']])
        ->and($set->leavesUnenforced())->toBeTrue()
        ->and($set->stricter)->toBe([])
        ->and($set->partialBody)->toBeFalse();
});

// The names the finding lists are the ones the rules ask for: a `readOnly` name is never sent, so a merge patch is never
// refused over it, and listing it would send a client looking for a `422` that cannot come.
it('lists only the names the request asks of a merge patch held to the list as written', function (): void {
    $body = objectSchema([
        'id' => new Schema(types: [SchemaType::String], readOnly: true),
        'name' => new Schema(types: [SchemaType::String]),
        'title' => new Schema(types: [SchemaType::String]),
    ], ['id', 'name', 'title']);
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'post',
        content: ['application/json' => $body, 'application/merge-patch+json' => $body],
    ), new RuleSetOptions);
    $gap = implode(' ', array_filter($set->findings, static fn (string $line): bool => str_contains($line, 'one rule set cannot read')));

    expect($set->rules['id'])->toBe(['sometimes', 'string'])
        ->and($set->unenforced)->toBe(['stricterRequired' => ['`name`', '`title`']])
        ->and($gap)->toContain('leaves out `name` and `title` answers `422`')
        ->and($gap)->not->toContain('`id`');
});

/**
 * The sentence a merge patch read alone writes for each nested object whose schema requires names.
 */
function nestedMergeLine(string $label, string $names): string
{
    return sprintf(
        'A JSON merge patch (RFC 7396) merges `%s` into the stored object, so its required list (%s) is read as empty here, as the body\'s is.',
        $label,
        $names,
    );
}

/**
 * The lines of a rule set that say a nested object of a merge patch is read as empty.
 *
 * @return list<string>
 */
function nestedMergeLines(RuleSet $set): array
{
    return array_values(array_filter($set->information, static fn (string $line): bool => str_contains($line, 'into the stored object')));
}

/**
 * A `Category` that holds a `Category` as `parent` and a list of them as `children`, which a merge patch reads to a
 * stated depth.
 */
function recursiveCategory(): Schema
{
    return new Schema(
        name: 'Category',
        types: [SchemaType::Object],
        properties: [
            'name' => new Schema(types: [SchemaType::String]),
            'parent' => Schema::recursion('#/components/schemas/Category', 'Category'),
            'children' => new Schema(types: [SchemaType::Array], items: Schema::recursion('#/components/schemas/Category', 'Category')),
        ],
        required: ['name'],
        maxDepth: 2,
        source: '#/components/schemas/Category',
    );
}

it('reads the required list of a nested object of a merge patch as empty', function (
    Schema $body,
    string $method,
    array $rules,
    array $lines,
): void {
    $set = RuleSetBuilder::for(operationWithInput(method: $method, content: ['application/merge-patch+json' => $body]), new RuleSetOptions);

    foreach ($rules as $key => $expected) {
        expect($set->rules[$key])->toBe($expected);
    }

    expect($set->unenforced)->toBe([])
        ->and($set->leavesUnenforced())->toBeFalse()
        ->and(nestedMergeLines($set))->toBe($lines);
})->with(function (): array {
    $text = new Schema(types: [SchemaType::String]);
    $address = static fn (array $required): Schema => objectSchema(['city' => $text, 'street' => $text], array_values($required));
    $line = nestedMergeLine(...);
    $rows = [];

    foreach (['patch', 'post', 'put'] as $method) {
        $rows['an inline object, on a '.$method] = [
            objectSchema(['address' => $address(['city', 'street'])]), $method,
            ['address' => ['sometimes', 'array'], 'address.city' => ['sometimes', 'string']],
            [$line('address', '`city` and `street`')],
        ];
    }

    $geo = objectSchema(['lat' => new Schema(types: [SchemaType::Number])], ['lat']);

    return [...$rows,
        'an object two levels down' => [
            objectSchema(['address' => objectSchema(['city' => $text, 'geo' => $geo], ['city'])]), 'patch',
            ['address' => ['sometimes', 'array'], 'address.geo' => ['sometimes', 'array']],
            [$line('address', '`city`'), $line('address.geo', '`lat`')],
        ],
        'a referenced object' => [
            objectSchema(['address' => new Schema(name: 'Address', types: [SchemaType::Object], properties: ['city' => $text], required: ['city'], source: '#/components/schemas/Address')]), 'patch',
            ['address' => ['sometimes', 'array']],
            [$line('address', '`city`')],
        ],
        // The branches' required lists are merged before the object is read, so the merged one is the list that is emptied.
        'an object made of two branches' => [
            objectSchema(['address' => new Schema(allOf: [$address(['city']), $address(['street'])])]), 'patch',
            ['address' => ['sometimes', 'array']],
            [$line('address', '`city` and `street`')],
        ],
        'the value object of a map' => [
            objectSchema(['tags' => new Schema(types: [SchemaType::Object], additionalPropertiesSchema: objectSchema(['label' => $text, 'color' => $text], ['label']))]), 'patch',
            ['tags' => ['sometimes', 'array'], 'tags.*' => ['array']],
            [$line('tags.*', '`label`')],
        ],
        'the levels of a recursion' => [
            recursiveCategory(), 'patch',
            ['parent' => ['sometimes', 'array'], 'parent.parent' => ['sometimes', 'array'], 'parent.parent.parent' => ['missing']],
            [$line('parent', '`name`'), $line('parent.parent', '`name`')],
        ],
    ];
});

it('keeps the required list of an object a merge patch holds in a list, and says nothing of it', function (
    Schema $body,
    string $method,
    string $mediaType,
    array $rules,
    array $query = [],
    array $lines = [],
): void {
    $set = RuleSetBuilder::for(operationWithInput(method: $method, content: [$mediaType => $body], query: array_values($query)), new RuleSetOptions);

    foreach ($rules as $key => $expected) {
        expect($set->rules[$key])->toBe($expected);
    }

    expect($set->unenforced)->toBe([])
        ->and(nestedMergeLines($set))->toBe($lines);
})->with(function (): array {
    $text = new Schema(types: [SchemaType::String]);
    $address = static fn (array $required): Schema => objectSchema(['city' => $text, 'street' => $text], array_values($required));
    $items = static fn (Schema $item): Schema => new Schema(types: [SchemaType::Array], items: $item);

    return [
        'an object in the items of an array' => [
            objectSchema(['homes' => $items($address(['city']))]), 'patch', 'application/merge-patch+json',
            ['homes.*' => ['array', 'required_array_keys:city']],
        ],
        'an object below the object of an item' => [
            objectSchema(['homes' => $items(objectSchema(['geo' => $address(['city'])], ['geo']))]), 'patch', 'application/merge-patch+json',
            ['homes.*' => ['array', 'required_array_keys:geo'], 'homes.*.geo' => ['sometimes', 'array', 'required_array_keys:city']],
        ],
        'the children of a recursion, and the parent of each' => [
            recursiveCategory(), 'patch', 'application/merge-patch+json',
            ['children.*' => ['array', 'required_array_keys:name'], 'children.*.parent' => ['sometimes', 'array', 'required_array_keys:name']],
            [], [nestedMergeLine('parent', '`name`'), nestedMergeLine('parent.parent', '`name`')],
        ],
        'an application/json PATCH' => [
            objectSchema(['address' => $address(['city', 'street'])]), 'patch', 'application/json',
            ['address' => ['sometimes', 'array', 'required_array_keys:city,street']],
        ],
        'a nested object that requires nothing' => [
            objectSchema(['address' => $address([])]), 'patch', 'application/merge-patch+json',
            ['address' => ['sometimes', 'array']],
        ],
        // A query string is never merged into anything: the merge patch is the body's media type only.
        'a deepObject query parameter, beside a merge patch' => [
            objectSchema(['name' => $text]), 'patch', 'application/merge-patch+json',
            ['filter.range' => ['sometimes', 'array', 'required_array_keys:city,street']],
            [new QueryParameter('filter', objectSchema(['range' => $address(['city', 'street'])], ['range']), required: true, style: 'deepObject', explode: true)],
        ],
    ];
});

// The nested object is read in full beside `application/json` or a form, which reads the list as written, so a merge
// patch that leaves a name out is refused: stricter than the contract, and counted, on every method and either reading.
it('keeps the required list of a nested object of a merge patch beside application/json or a form, and counts it', function (
    string $other,
    string $method,
    RuleSetOptions $options,
    array $required,
    array $names,
): void {
    $text = new Schema(types: [SchemaType::String]);
    $body = objectSchema(['name' => $text, 'address' => objectSchema(['city' => $text, 'street' => $text], ['city', 'street'])], array_values($required));
    $set = RuleSetBuilder::for(operationWithInput(method: $method, content: [$other => $body, 'application/merge-patch+json' => $body]), $options);
    $gap = array_values(array_filter($set->findings, static fn (string $line): bool => str_contains($line, 'merges `address` into the stored object')));

    expect($set->rules['address'])->toContain('required_array_keys:city,street')
        ->and($set->unenforced)->toBe(['stricterRequired' => $names])
        ->and($set->leavesUnenforced())->toBeTrue()
        ->and($gap)->toHaveCount(1)
        ->and($gap[0])->toContain('this body is also read as `'.$other.'`')
        ->and($gap[0])->toContain('send it without `city` and `street`')
        ->and($gap[0])->not->toContain('is read in full');
})->with(function (): array {
    $rows = [];

    foreach (['application/json', 'application/x-www-form-urlencoded'] as $other) {
        foreach ([
            'a PATCH under partial' => ['patch', new RuleSetOptions(patchReading: PatchReading::Partial)],
            'a PATCH under as_written' => ['patch', new RuleSetOptions(patchReading: PatchReading::AsWritten)],
            'a POST' => ['post', new RuleSetOptions],
            'a PUT' => ['put', new RuleSetOptions],
        ] as $label => [$method, $options]) {
            $rows[$other.', '.$label] = [$other, $method, $options, [], ['`address.city`', '`address.street`']];
        }
    }

    // The root gap and the nested one share the key, the root's name first.
    $rows['application/json, a POST whose root requires a name'] = [
        'application/json', 'post', new RuleSetOptions, ['name'], ['`name`', '`address.city`', '`address.street`'],
    ];

    return $rows;
});

it('records no required for a name a nested object of a merge patch drops', function (
    string $mediaType,
    string $method,
    Schema $object,
    array $keywords,
): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: $method,
        content: [$mediaType => objectSchema(['c' => new Schema(types: [SchemaType::String]), 'address' => $object])],
    ), new RuleSetOptions);

    expect($set->unenforced['dependentRequired'] ?? [])->toBe($keywords['dependentRequired'])
        ->and($set->unenforced['required'] ?? [])->toBe($keywords['required']);
})->with(function (): array {
    $text = new Schema(types: [SchemaType::String]);
    $starred = objectSchema(['a*b' => $text, 'city' => $text], ['a*b']);
    $dependent = new Schema(types: [SchemaType::Object], properties: ['a*b' => $text, 'c' => $text], required: ['a*b'], dependentRequired: ['c' => ['a*b']]);

    return [
        'a starred required name, in a merge patch read alone' => ['application/merge-patch+json', 'patch', $starred, ['required' => [], 'dependentRequired' => []]],
        'a starred required name, in application/json (control)' => ['application/json', 'put', $starred, ['required' => ['`address.a*b`'], 'dependentRequired' => []]],
        'a starred name both required and a dependent, in a merge patch read alone' => ['application/merge-patch+json', 'patch', $dependent, ['required' => [], 'dependentRequired' => ['`address.a*b`']]],
        'a starred name both required and a dependent, in application/json (control)' => ['application/json', 'put', $dependent, ['required' => ['`address.a*b`'], 'dependentRequired' => []]],
    ];
});

it('reads a merge patch beside a form as one rule set', function (): void {
    $avatar = new Schema(types: [SchemaType::String], isFilePart: true);
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: [
            'multipart/form-data' => objectSchema(['name' => new Schema(types: [SchemaType::String]), 'avatar' => $avatar], ['name']),
            'application/merge-patch+json' => objectSchema(['name' => new Schema(types: [SchemaType::String]), 'avatar' => $avatar], ['name']),
        ],
    ), new RuleSetOptions);

    expect($set->rules['name'])->toBe(['sometimes', 'string'])
        ->and($set->rules['avatar'])->toBe(['sometimes', 'string'])
        ->and($set->multipart)->toBeFalse()
        ->and(implode(' ', $set->findings))->toContain('A part the schema marks as a file is then read as a string')
        ->and($set->unenforced)->toHaveKey('format');
});

it('says a JSON Patch beside a merge patch is read as JSON on its real content', function (string $other, bool $says): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: [
            'application/merge-patch+json' => namedBody(),
            $other => namedBody(),
        ],
    ), new RuleSetOptions);
    $findings = implode(' ', $set->findings);

    expect($set->unenforced['content'])->toBe(['`'.$other.'`'])
        ->and($findings)->toContain('The body declares `'.$other.'`, which this package does not read');

    if ($says) {
        expect($findings)->toContain('A client that sends `'.$other.'` is read as JSON, since Laravel reads every `+json` type as JSON, and is judged by the rules of `application/merge-patch+json` on its real content: a body that is not a JSON object (a JSON Patch is a list) answers `422`, and an object is held to those rules, though the contract accepts the request.')
            ->and($findings)->not->toContain('on an empty body');
    } else {
        expect($findings)->toContain('judged by the rules of `application/merge-patch+json` on an empty body')
            ->and($findings)->not->toContain('read as JSON');
    }
})->with([
    'a JSON Patch' => ['application/json-patch+json', true],
    'XML' => ['application/xml', false],
]);

it('reads the other media type and leaves a merge patch of another schema unread', function (
    string $other,
    string $sentence,
): void {
    $avatar = new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: 'image/png');
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'post',
        content: [
            $other => objectSchema(['title' => new Schema(types: [SchemaType::String]), 'avatar' => $avatar], ['title']),
            'application/merge-patch+json' => objectSchema(['name' => new Schema(types: [SchemaType::String])]),
        ],
    ), new RuleSetOptions);
    $findings = implode(' ', $set->findings);

    expect(array_keys($set->rules))->toBe(['title', 'avatar'])
        ->and($set->unenforced['content'])->toBe(['`application/merge-patch+json`'])
        ->and($findings)->toContain($sentence)
        ->and($findings)->not->toContain('on an empty body')
        ->and($findings)->not->toContain('over one schema')
        ->and($set->multipart)->toBe($other === 'multipart/form-data');

    if ($other === 'multipart/form-data') {
        expect($set->rules['avatar'])->toBe(['sometimes', 'file', 'mimetypes:image/png'])
            ->and($findings)->not->toContain('A part the schema marks as a file is then read as a string');
    }
})->with([
    'application/json' => [
        'application/json',
        'is read as JSON, since Laravel reads every `+json` type as JSON, and is judged by the rules of `application/json` on its real content: a body that is not a JSON object answers `422`',
    ],
    'a urlencoded form' => [
        'application/x-www-form-urlencoded',
        'is read as JSON, since Laravel reads every `+json` type as JSON, and is judged by the rules of `application/x-www-form-urlencoded` on its real JSON content: an object is held to those rules',
    ],
    'multipart/form-data' => [
        'multipart/form-data',
        'is read as JSON, since Laravel reads every `+json` type as JSON, and is judged by the rules of `multipart/form-data` on its real JSON content: an object is held to those rules',
    ],
]);

it('reads a merge patch beside multipart over one schema with the file part as a string', function (): void {
    $avatar = new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: 'image/png');
    $body = objectSchema(['avatar' => $avatar]);
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'post',
        content: ['multipart/form-data' => $body, 'application/merge-patch+json' => $body],
    ), new RuleSetOptions);

    expect($set->rules['avatar'])->toBe(['sometimes', 'string'])
        ->and($set->multipart)->toBeFalse()
        ->and(implode(' ', $set->findings))->toContain('A part the schema marks as a file is then read as a string')
        ->and($set->unenforced)->not->toHaveKey('content');
});

// --- requests.patch: how a PATCH body's required list is read when its media type does not say ---

/**
 * The options of an application that set `requests.patch` to `as_written`.
 */
function asWritten(): RuleSetOptions
{
    return new RuleSetOptions(patchReading: PatchReading::AsWritten);
}

it('reads a PATCH as written under requests.patch as_written', function (): void {
    $properties = [
        'title' => new Schema(types: [SchemaType::String]),
        'published' => new Schema(types: [SchemaType::Boolean]),
        'note' => new Schema(types: [SchemaType::String]),
    ];
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: ['application/json' => objectSchema($properties, ['title', 'published'])],
    ), asWritten());

    expect($set->rules)->toBe([
        'title' => ['present', 'string'],
        'published' => ['required', 'boolean:strict'],
        'note' => ['sometimes', 'string'],
    ])
        ->and($set->partialBody)->toBeFalse()
        ->and(implode(' ', $set->findings))->not->toContain('A `PATCH`')
        ->and(implode(' ', $set->findings))->not->toContain('required list')
        ->and($set->information)->toBe([])
        ->and($set->leavesUnenforced())->toBeFalse();
});

it('reads an optional PATCH body through its siblings under requests.patch as_written', function (): void {
    $body = objectSchema(
        ['title' => new Schema(types: [SchemaType::String]), 'note' => new Schema(types: [SchemaType::String])],
        ['title', 'note'],
    );
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: ['application/json' => $body],
        bodyRequired: false,
    ), asWritten());

    expect($set->rules)->toBe([
        'title' => ['present_with:note', 'string'],
        'note' => ['present_with:title', 'string'],
    ])
        ->and($set->requiredOnceSent)->toBe(['title' => 'present', 'note' => 'present']);
});

it('reads a required nullable JSON PATCH body through its required keys under requests.patch as_written', function (): void {
    $body = nullableObjectSchema(
        ['street' => new Schema(types: [SchemaType::String]), 'age' => new Schema(types: [SchemaType::Integer])],
        ['street', 'age'],
    );
    $set = RuleSetBuilder::for(operationWithInput(method: 'patch', content: ['application/json' => $body]), asWritten());

    expect($set->rules['street'])->toBe(['present_with:age', 'string'])
        ->and($set->requiredOnceSent)->toBe(['street' => 'present', 'age' => 'required']);
});

it('asks the required names of a form PATCH under requests.patch as_written', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: ['multipart/form-data' => objectSchema(
            ['page' => new Schema(types: [SchemaType::Integer]), 'other' => new Schema(types: [SchemaType::String]), 'page[*]' => new Schema(types: [SchemaType::Integer])],
            ['page'],
        )],
    ), asWritten());

    expect($set->rules['page'])->toBe(['required', 'integer', 'numeric'])
        ->and($set->whenNotArray)->toBe([])
        ->and($set->stricter)->toHaveCount(1)
        ->and($set->stricter[0])->toContain('The contract asks for `page`');
});

it('asks a file part of a PATCH under requests.patch as_written', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: ['multipart/form-data' => objectSchema(['avatar' => new Schema(types: [SchemaType::String], isFilePart: true)], ['avatar'])],
    ), asWritten());

    expect($set->rules['avatar'])->toBe(['required', 'file']);
});

it('keeps the empty-form sentence of a required form PATCH only where nothing asks a field under requests.patch as_written', function (PatchReading $reading, bool $says): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: ['multipart/form-data' => objectSchema(['a' => new Schema(types: [SchemaType::String])], ['a'])],
    ), new RuleSetOptions(patchReading: $reading));

    expect(str_contains(implode("\n", $set->findings), 'a form with a `Content-Type` and no field'))->toBe($says);
})->with([
    'partial, every name is optional' => [PatchReading::Partial, true],
    'as_written, a required name refuses the empty form' => [PatchReading::AsWritten, false],
]);

it('gives a PATCH under requests.patch as_written the rule set of a PUT', function (Closure $operation): void {
    $patch = RuleSetBuilder::for($operation('patch'), asWritten());
    $put = RuleSetBuilder::for($operation('put'), new RuleSetOptions);

    expect($patch->rules)->toEqual($put->rules)
        ->and($patch->requiredOnceSent)->toBe($put->requiredOnceSent)
        ->and($patch->whenNotArray)->toBe($put->whenNotArray)
        ->and($patch->dropsArray)->toBe($put->dropsArray)
        ->and($patch->stricter)->toBe($put->stricter)
        ->and($patch->unenforced)->toBe($put->unenforced)
        ->and($patch->uncheckedNames)->toBe($put->uncheckedNames)
        ->and($patch->partialBody)->toBeFalse();
})->with(function (): array {
    $text = new Schema(types: [SchemaType::String]);
    $form = static fn (array $media, Schema $body, bool $required = true): Closure => static fn (string $method): Operation => operationWithInput(
        method: $method,
        content: array_fill_keys($media, $body),
        bodyRequired: $required,
    );

    return [
        'a nullable root with dotted names' => [$form(['application/json'], nullableAddressSchema())],
        'a nullable root, JSON and a form' => [$form(['application/json', 'application/x-www-form-urlencoded'], nullableAddressSchema())],
        'a required list beside an optional body' => [$form(['application/json'], objectSchema(['a' => $text, 'b' => $text], ['a', 'b']), false)],
        'a name beside a wildcard name' => [$form(['multipart/form-data'], objectSchema(
            ['page' => new Schema(types: [SchemaType::Integer]), 'page[*]' => new Schema(types: [SchemaType::Integer])],
            ['page'],
        ))],
        'a name beside a name below it' => [$form(['multipart/form-data'], objectSchema(
            ['page' => new Schema(types: [SchemaType::Integer]), 'page[size]' => new Schema(types: [SchemaType::Integer])],
            ['page'],
        ))],
        'a name a dependentRequired asks for' => [$form(['multipart/form-data'], new Schema(
            types: [SchemaType::Object],
            properties: ['page' => new Schema(types: [SchemaType::Integer]), 'other' => $text, 'page[*]' => new Schema(types: [SchemaType::Integer])],
            dependentRequired: ['other' => ['page']],
        ))],
        'a file part' => [$form(['multipart/form-data'], objectSchema(['avatar' => new Schema(types: [SchemaType::String], isFilePart: true)], ['avatar']))],
        'a nested object that requires names' => [$form(['application/json'], objectSchema(
            ['address' => objectSchema(['city' => $text], ['city'])],
            ['address'],
        ))],
    ];
});

it('names requests.patch in the sentence of a partial PATCH', function (string $media): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: [$media => objectSchema(['a' => new Schema(types: [SchemaType::String]), 'b' => new Schema(types: [SchemaType::String])], ['a', 'b'])],
    ), new RuleSetOptions);

    expect(array_values(array_filter($set->information, static fn (string $line): bool => str_starts_with($line, 'A `PATCH`'))))->toBe([
        'A `PATCH` is a partial update, so the schema\'s required list (`a` and `b`) is read as empty here. Every property is '
            .'`sometimes`. `requests.patch` set to `as_written` reads it as written.',
    ]);
})->with([
    'JSON' => ['application/json'],
    'a form' => ['application/x-www-form-urlencoded'],
]);

it('keeps a merge patch partial whatever requests.patch says', function (string $method): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: $method,
        content: ['application/merge-patch+json' => namedBody()],
    ), asWritten());

    expect($set->rules['name'])->toBe(['sometimes', 'string'])
        ->and($set->partialBody)->toBeTrue()
        ->and(implode(' ', $set->information))->toContain(MERGE_PATCH_SENTENCE.' (`name`) is read as empty here, whatever `requests.patch` says. Every top-level property is `sometimes`.')
        ->and($set->unenforced)->not->toHaveKey('content')
        ->and($set->leavesUnenforced())->toBeFalse();
})->with(['patch' => 'patch', 'put' => 'put']);

it('counts a merge patch held beside application/json to the list requests.patch as_written reads', function (PatchReading $reading, bool $counted): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: ['application/json' => namedBody(), 'application/merge-patch+json' => namedBody()],
    ), new RuleSetOptions(patchReading: $reading));

    expect($set->rules['name'])->toBe($counted ? ['present', 'string'] : ['sometimes', 'string'])
        ->and($set->unenforced)->toBe($counted ? ['stricterRequired' => ['`name`']] : [])
        ->and($set->leavesUnenforced())->toBe($counted)
        ->and($set->stricter)->toBe([])
        ->and($set->partialBody)->toBe(! $counted);
})->with([
    'partial lifts the gap' => [PatchReading::Partial, false],
    'as_written counts it' => [PatchReading::AsWritten, true],
]);

it('reads a PUT and a POST the same under either requests.patch value', function (string $method, PatchReading $reading): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: $method,
        content: ['application/json' => namedBody()],
    ), new RuleSetOptions(patchReading: $reading));

    expect($set->rules['name'])->toBe(['present', 'string'])
        ->and($set->partialBody)->toBeFalse();
})->with([
    'a put, partial' => ['put', PatchReading::Partial],
    'a put, as_written' => ['put', PatchReading::AsWritten],
    'a post, partial' => ['post', PatchReading::Partial],
    'a post, as_written' => ['post', PatchReading::AsWritten],
]);

// --- Every constraint maps or reports: one case per row of the table ---

/**
 * The rules one field gets, alone in an otherwise empty object body.
 *
 * @return list<string|InRule|MultipleOf|NullOrAbsent|WholeNumber>
 */
function fieldRules(Schema $field): array
{
    return rulesFor(['field' => $field])['field'];
}

it('maps each constraint to the Laravel rule that means the same thing', function (
    Schema $field,
    array $expected,
): void {
    expect(fieldRules($field))->toEqual($expected);
})->with([
    // Beside `string`, `min` and `max` count characters.
    'minLength, maxLength' => [
        new Schema(types: [SchemaType::String], minLength: 2, maxLength: 10),
        ['sometimes', 'string', 'min:2', 'max:10'],
    ],
    // Beside `integer` or `numeric`, they compare the value.
    'minimum, maximum' => [
        new Schema(types: [SchemaType::Integer], minimum: 1.0, maximum: 9.0),
        ['sometimes', new WholeNumber, 'numeric', 'min:1', 'max:9'],
    ],
    'exclusiveMinimum, exclusiveMaximum' => [
        new Schema(types: [SchemaType::Number], exclusiveMinimum: 0.0, exclusiveMaximum: 1.5),
        ['sometimes', 'numeric:strict', 'gt:0', 'lt:1.5'],
    ],
    'multipleOf' => [
        new Schema(types: [SchemaType::Number], multipleOf: 0.25),
        ['sometimes', 'numeric:strict', new MultipleOf('0.25')],
    ],
    'format: date' => [
        new Schema(types: [SchemaType::String], format: 'date'),
        ['sometimes', 'string', 'date_format:Y-m-d'],
    ],
    'format: date-time' => [
        new Schema(types: [SchemaType::String], format: 'date-time'),
        [
            'sometimes',
            'string',
            'regex:/^[0-9]{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])[Tt]([01][0-9]|2[0-3]):[0-5][0-9]:([0-5][0-9]|60)(\.[0-9]+)?([Zz]|[+-]([01][0-9]|2[0-3]):[0-5][0-9])$/D',
            'date',
        ],
    ],
    'format: email' => [new Schema(types: [SchemaType::String], format: 'email'), ['sometimes', 'string', 'email']],
    'format: uuid' => [new Schema(types: [SchemaType::String], format: 'uuid'), ['sometimes', 'string', 'uuid']],
    'format: ipv4' => [new Schema(types: [SchemaType::String], format: 'ipv4'), ['sometimes', 'string', 'ipv4']],
    'format: ipv6' => [new Schema(types: [SchemaType::String], format: 'ipv6'), ['sometimes', 'string', 'ipv6']],
    // `int32` is a range, so it is two bounds, and a bound the contract states beside it is kept when it is tighter.
    'format: int32' => [
        new Schema(types: [SchemaType::Integer], format: 'int32'),
        ['sometimes', new WholeNumber, 'numeric', 'min:-2147483648', 'max:2147483647'],
    ],
    'format: int32 with tighter bounds' => [
        new Schema(types: [SchemaType::Integer], format: 'int32', minimum: 1.0, maximum: 100.0),
        ['sometimes', new WholeNumber, 'numeric', 'min:1', 'max:100'],
    ],
    'format: int32 with looser bounds' => [
        new Schema(types: [SchemaType::Integer], format: 'int32', minimum: -5000000000.0, maximum: 5000000000.0),
        ['sometimes', new WholeNumber, 'numeric', 'min:-2147483648', 'max:2147483647'],
    ],
    'format: int32 with one tighter bound' => [
        new Schema(types: [SchemaType::Integer], format: 'int32', maximum: 10.0),
        ['sometimes', new WholeNumber, 'numeric', 'min:-2147483648', 'max:10'],
    ],
    // `integer` is PHP's `FILTER_VALIDATE_INT`, which is the 64-bit range, and `numeric` takes any JSON number.
    'format: int64 on an integer' => [new Schema(types: [SchemaType::Integer], format: 'int64'), ['sometimes', new WholeNumber, 'numeric']],
    'format: double on a number' => [new Schema(types: [SchemaType::Number], format: 'double'), ['sometimes', 'numeric:strict']],
    // An annotation for a form to hide what is typed: it asserts nothing.
    'format: password' => [new Schema(types: [SchemaType::String], format: 'password'), ['sometimes', 'string']],
    // `D` gives PCRE's `$` the ECMA-262 reading, and `u` counts a multibyte
    // character as one.
    'pattern' => [
        new Schema(types: [SchemaType::String], pattern: '^[a-z]+/[a-z]+$'),
        ['sometimes', 'string', 'regex:/^[a-z]+\/[a-z]+$/uD'],
    ],
    // An array, never `in:a,b`: a comma inside a value would split it.
    'enum' => [
        new Schema(types: [SchemaType::String], enum: ['a,b', 'c']),
        ['sometimes', 'string', new InRule(['a,b', 'c'])],
    ],
    // A value has to satisfy the type list and the enumeration at once, so
    // `null` is allowed only when both allow it.
    'enum with null, type allowing null' => [
        new Schema(types: [SchemaType::String, SchemaType::Null], enum: ['a', null]),
        ['sometimes', 'nullable', 'string', new InRule(['a'])],
    ],
    'enum with null, type refusing it' => [
        new Schema(types: [SchemaType::String], enum: ['a', null]),
        ['sometimes', 'string', new InRule(['a'])],
    ],
    'type allowing null, enum refusing it' => [
        new Schema(types: [SchemaType::String, SchemaType::Null], enum: ['a']),
        ['sometimes', 'string', new InRule(['a'])],
    ],
    // `Rule::in` compares as strings; every allowed value being a string is the
    // contract saying the field is one.
    'an untyped enumeration of strings' => [
        new Schema(enum: ['1', '2']),
        ['sometimes', 'string', new InRule(['1', '2'])],
    ],
    // `list` beside `array`: Laravel's `array` passes for an associative one.
    'an array, minItems, maxItems' => [
        new Schema(types: [SchemaType::Array], minItems: 1, maxItems: 3),
        ['sometimes', 'array', 'list', 'min:1', 'max:3'],
    ],
    'an object that closes itself' => [
        new Schema(types: [SchemaType::Object], properties: ['a' => new Schema], additionalProperties: false),
        ['sometimes', 'array:a'],
    ],
]);

it('keys the element rules of an array under field.*', function (): void {
    expect(rulesFor(['tags' => new Schema(
        types: [SchemaType::Array],
        items: new Schema(types: [SchemaType::String], maxLength: 20),
        uniqueItems: true,
    )]))->toBe([
        'tags' => ['sometimes', 'array', 'list'],
        // `distinct:strict` rather than `distinct`: the loose comparison
        // would call `1` and `"1"` the same element.
        'tags.*' => ['string', 'max:20', 'distinct:strict'],
    ]);
});

// JSON Schema compares two numbers by value, so `1` and `1.0` are one element, and Laravel's `distinct` does too.
// `distinct:strict` would call them two. A string has no second spelling, nor does a boolean in JSON, and `"1"` and
// `"01"` are two strings, so those keep the strict comparison. A form's boolean has two (`"true"` and `"1"`), a gap
// the guide states.
it('compares the numbers of a unique list by value', function (string $mediaType, SchemaType $type, array $element): void {
    $set = RuleSetBuilder::for(operationWithInput(content: [$mediaType => objectSchema(['xs' => uniqueListOf($type)])]), new RuleSetOptions);

    expect($set->rules['xs.*'])->toEqual($element)
        ->and(implode('', $set->findings))->not->toContain('uniqueItems');
})->with([
    'integers in a JSON body' => ['application/json', SchemaType::Integer, [new WholeNumber, 'numeric', 'distinct']],
    'numbers in a JSON body' => ['application/json', SchemaType::Number, ['numeric:strict', 'distinct']],
    'integers in a form body' => ['application/x-www-form-urlencoded', SchemaType::Integer, ['integer', 'numeric', 'distinct']],
    'numbers in a form body' => ['application/x-www-form-urlencoded', SchemaType::Number, ['numeric', 'distinct']],
    'strings in a JSON body' => ['application/json', SchemaType::String, ['string', 'distinct:strict']],
    'booleans in a JSON body' => ['application/json', SchemaType::Boolean, ['boolean:strict', 'distinct:strict']],
]);

// A query string has no element rule: an array query parameter gets its presence rule and nothing else.
it('writes no element rule for the unique list of a query parameter', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [new QueryParameter('ids', uniqueListOf(SchemaType::Integer), required: true)],
    ), new RuleSetOptions);

    expect($set->rules)->toBe(['ids' => ['present']]);
});

/**
 * An array of one scalar type that may not repeat an element.
 */
function uniqueListOf(SchemaType $type): Schema
{
    return new Schema(types: [SchemaType::Array], items: new Schema(types: [$type]), uniqueItems: true);
}

// JSON Schema's `required` asks for keys on the object itself, and so does
// `required_array_keys`. On the parent rather than on each child, so a nullable
// object may be `null`: a child's rule would fire on the parent's key whatever
// its value.
it('keys a nested object with dots, and asks the object for its required keys', function (): void {
    expect(rulesFor(['address' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'city' => new Schema(types: [SchemaType::String]),
            'floor' => new Schema(types: [SchemaType::Integer]),
            'note' => new Schema(types: [SchemaType::String]),
        ],
        required: ['city', 'floor'],
    )], ['address']))->toEqual([
        'address' => ['present', 'array', 'required_array_keys:city,floor'],
        'address.city' => ['sometimes', 'string'],
        'address.floor' => ['sometimes', new WholeNumber, 'numeric'],
        'address.note' => ['sometimes', 'string'],
    ]);
});

// The same for an array element, which keeps `[null]` acceptable when the
// element may be null.
it('asks an array element for its required keys', function (): void {
    expect(rulesFor(['lines' => new Schema(
        types: [SchemaType::Array],
        items: new Schema(
            types: [SchemaType::Object],
            properties: ['sku' => new Schema(types: [SchemaType::String])],
            required: ['sku'],
        ),
    )]))->toBe([
        'lines' => ['sometimes', 'array', 'list'],
        'lines.*' => ['array', 'required_array_keys:sku'],
        'lines.*.sku' => ['sometimes', 'string'],
    ]);
});

it('reads dependentRequired as a presence that follows its trigger', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'card' => new Schema(types: [SchemaType::String]),
            'postcode' => new Schema(types: [SchemaType::String]),
        ],
        dependentRequired: ['card' => ['postcode', 'billing']],
    )]), new RuleSetOptions);

    expect($set->rules)->toBe([
        'card' => ['sometimes', 'string'],
        'postcode' => ['present_with:card', 'string'],
        'billing' => ['present_with:card'],
    ]);
});

// "All or none": nothing sent, nothing required; one sent, the rest required.
it('makes an optional body all or none', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema([
            'street' => new Schema(types: [SchemaType::String]),
            'city' => new Schema(types: [SchemaType::String]),
            'code' => new Schema(types: [SchemaType::Integer]),
        ], ['street', 'city', 'code'])],
        bodyRequired: false,
    ), new RuleSetOptions);

    expect($set->rules)->toEqual([
        'street' => ['present_with:city,code', 'string'],
        'city' => ['present_with:street,code', 'string'],
        // `present_with` even for an integer: `required_with` fires only on a
        // non-blank trigger, so `{"street": null}` would require nothing.
        'code' => ['present_with:street,city', new WholeNumber, 'numeric'],
    ]);
});

it('merges allOf into one rule set', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => new Schema(allOf: [
        objectSchema(['name' => new Schema(types: [SchemaType::String], maxLength: 50)], ['name']),
        objectSchema(['name' => new Schema(maxLength: 20), 'age' => new Schema(types: [SchemaType::Integer])]),
    ])]), new RuleSetOptions);

    // The tighter bound wins, and the required list accumulates.
    expect($set->rules)->toEqual([
        'name' => ['present', 'string', 'max:20'],
        'age' => ['sometimes', new WholeNumber, 'numeric'],
    ]);
});

it('refuses allOf branches that cannot be said as one', function (Schema $first, Schema $second, string $what): void {
    expect(fn () => RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => objectSchema(['field' => new Schema(allOf: [$first, $second])]),
    ]), new RuleSetOptions))->toThrow(ConflictingInputException::class, $what);
})->with([
    'two types' => [new Schema(types: [SchemaType::String]), new Schema(types: [SchemaType::Integer]), 'one branch is `string`'],
    'two enumerations' => [new Schema(enum: ['a']), new Schema(enum: ['b']), 'share no value'],
    'two formats' => [new Schema(format: 'email'), new Schema(format: 'uuid'), '`format`'],
    // JSON Schema's own trap: a closed branch forbids what the other declares.
    'a closed branch' => [
        new Schema(types: [SchemaType::Object], properties: ['a' => new Schema], additionalProperties: false),
        new Schema(types: [SchemaType::Object], properties: ['b' => new Schema]),
        'additionalProperties: false',
    ],
]);

// Each side of a property written in two branches is merged first, so an
// `allOf` nested inside it survives the outer merge.
it('keeps a nested allOf when two branches declare the same property', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => new Schema(allOf: [
        objectSchema(['code' => new Schema(types: [SchemaType::String])]),
        objectSchema(['code' => new Schema(allOf: [new Schema(maxLength: 3)])]),
    ])]), new RuleSetOptions);

    expect($set->rules['code'])->toBe(['sometimes', 'string', 'max:3']);
});

// An integer is a number, so the two branches agree on the integer.
it('merges integer and number into integer', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema([
        'n' => new Schema(allOf: [new Schema(types: [SchemaType::Number]), new Schema(types: [SchemaType::Integer])]),
    ])]), new RuleSetOptions);

    expect($set->rules['n'])->toEqual(['sometimes', new WholeNumber, 'numeric']);
});

// A dot is read as nesting before a key-list rule sees the data, and a comma
// splits the list, so such a name is reported rather than matching nothing.
it('reports a nested key name Laravel cannot list', function (string $name): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(['n' => new Schema(
        types: [SchemaType::Object],
        properties: [$name => new Schema(types: [SchemaType::String])],
        required: [$name],
        additionalProperties: false,
    )])]), new RuleSetOptions);

    expect($set->rules['n'])->toBe(['sometimes', 'array'])
        ->and(implode('', $set->findings))->toContain('cannot name in `required_array_keys`')
        ->and(implode('', $set->findings))->toContain('cannot name in `array:`');
})->with(['a dot' => ['a.b'], 'a comma' => ['a,b']]);

// `null` alone is a value no Laravel rule allows exactly, so it is reported
// rather than read as "anything".
it('reports an enumeration of null alone', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema([
        'field' => new Schema(enum: [null]),
    ])]), new RuleSetOptions);

    expect(implode('', $set->findings))->toContain('`field` states `enum`');
});

// `distinct` compares across the whole outer list under a wildcard, and never
// compares object or array elements themselves, so both shapes are reported.
it('reports uniqueItems where distinct would not mean it', function (Schema $field): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(['field' => $field])]), new RuleSetOptions);

    expect(json_encode($set->rules))->not->toContain('distinct')
        ->and(implode('', $set->findings))->toContain('`uniqueItems`');
})->with([
    'an array under another array' => [new Schema(
        types: [SchemaType::Array],
        items: new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::String]), uniqueItems: true),
    )],
    'object elements' => [new Schema(
        types: [SchemaType::Array],
        items: new Schema(types: [SchemaType::Object]),
        uniqueItems: true,
    )],
    // The 3.0 idiom of wrapping a `$ref` in `allOf`: the type is only known
    // once the branches are merged.
    'object elements behind allOf' => [new Schema(
        types: [SchemaType::Array],
        items: new Schema(allOf: [new Schema(types: [SchemaType::Object])]),
        uniqueItems: true,
    )],
    'untyped elements' => [new Schema(types: [SchemaType::Array], items: new Schema, uniqueItems: true)],
    'no items at all' => [new Schema(types: [SchemaType::Array], uniqueItems: true)],
    // `distinct` lets two nulls through.
    'nullable scalar elements' => [new Schema(
        types: [SchemaType::Array],
        items: new Schema(types: [SchemaType::String, SchemaType::Null]),
        uniqueItems: true,
    )],
]);

it('closes the root to the keys it declares', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => new Schema(
        types: [SchemaType::Object],
        properties: ['a' => new Schema(types: [SchemaType::String])],
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect($set->closedKeys)->toBe(['a']);
});

it('leaves the root open when it does not close itself', function (): void {
    expect(RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema([])]), new RuleSetOptions)->closedKeys)
        ->toBeNull();
});

it('reports what no Laravel rule means the same as', function (Schema $field, string $reason): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(['field' => $field])]), new RuleSetOptions);

    expect(implode('', $set->findings))->toContain($reason);
})->with([
    // Laravel's `url` turns away the non-hierarchical URIs JSON Schema allows.
    'format: uri' => [new Schema(types: [SchemaType::String], format: 'uri'), '`format: uri`'],
    'a pattern using \d' => [new Schema(types: [SchemaType::String], pattern: '^\d+$'), 'uses `\d`'],
    'a pattern using lookbehind' => [new Schema(types: [SchemaType::String], pattern: '(?<=a)b'), 'lookbehind'],
    'a pattern PCRE cannot compile' => [new Schema(types: [SchemaType::String], pattern: '('), 'does not compile'],
    // Risk 2: without a type rule Laravel reads `min` as a string length.
    'a bound on an untyped field' => [new Schema(minimum: 1.0), '`field` states `minimum`'],
    'a recursion marker' => [Schema::recursion('#/components/schemas/Node'), 'points back at'],
    // A file part in a JSON body is a string: JSON cannot carry a file.
    'a file part in a JSON body' => [new Schema(types: [SchemaType::String], isFilePart: true), '`field` states `format`'],
]);

// `true` asks for nothing, so there is no rule for it to be missing: a finding
// about it would be noise on a keyword that constrains nothing.
it('says nothing about a nested object that allows undeclared fields', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema([
            'field' => new Schema(types: [SchemaType::Object], additionalProperties: true),
        ])],
    ), new RuleSetOptions);

    expect(implode('', $set->findings))->not->toContain('additionalProperties');
});

// A value schema is a constraint on every key the object does not declare. Beside declared properties the wildcard that
// carries it is guarded by the declared names, so a declared key keeps exactly its own rules (measured on Laravel's
// validator): the guard is recorded for every rule key written under the wildcard, with the step of the map's `*`.
it('judges a map\'s values beside declared properties, and spares the declared keys', function (bool $nested): void {
    $map = new Schema(types: [SchemaType::Object], properties: ['id' => new Schema(types: [SchemaType::Integer])], additionalPropertiesSchema: new Schema(types: [SchemaType::String]));
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $nested ? objectSchema(['meta' => $map]) : $map]), new RuleSetOptions);
    $wildcard = $nested ? 'meta.*' : '*';

    expect($set->rules[$nested ? 'meta.id' : 'id'])->toEqual(['sometimes', new WholeNumber, 'numeric'])
        ->and($set->rules[$wildcard])->toBe(['string'])
        ->and($set->undeclaredKeys)->toBe([$wildcard => [$nested ? 1 : 0 => ['id']]])
        ->and($set->unenforced)->toBe([])
        ->and(implode("\n", $set->findings))->not->toContain('additionalProperties');
})->with(['at the root' => [false], 'nested' => [true]]);

// Every rule key written under the wildcard is guarded, so a value's own children never reach a declared key either; a
// value that is a map itself adds its own step to the same guard, and the step counts unescaped dots only.
it('guards every rule key under the wildcard of a map beside declared properties', function (Schema $body, array $expected): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $body]), new RuleSetOptions);

    expect($set->undeclaredKeys)->toBe($expected);
})->with(function (): Generator {
    $string = new Schema(types: [SchemaType::String]);
    $integer = new Schema(types: [SchemaType::Integer]);
    $beside = static fn (Schema $value, string $declared = 'id'): Schema => new Schema(
        types: [SchemaType::Object],
        properties: [$declared => $string],
        additionalPropertiesSchema: $value,
    );

    yield 'a value schema of objects' => [
        objectSchema(['meta' => $beside(objectSchema(['n' => $integer], ['n']))]),
        ['meta.*' => [1 => ['id']], 'meta.*.n' => [1 => ['id']]],
    ];
    yield 'a value schema of lists' => [
        objectSchema(['meta' => $beside(new Schema(types: [SchemaType::Array], items: $integer))]),
        ['meta.*' => [1 => ['id']], 'meta.*.*' => [1 => ['id']]],
    ];
    yield 'under a list' => [
        objectSchema(['items' => new Schema(types: [SchemaType::Array], items: objectSchema(['meta' => $beside($integer)]))]),
        ['items.*.meta.*' => [3 => ['id']]],
    ];
    // The dot of the escaped name is not a step: the map's `*` is the second.
    yield 'under an escaped prefix' => [
        objectSchema(['a.b' => $beside($integer, 'c')]),
        ['a\\.b.*' => [1 => ['c']]],
    ];
    yield 'a value that is a map itself' => [
        objectSchema(['meta' => $beside($beside($integer, 'n'))]),
        ['meta.*' => [1 => ['id']], 'meta.*.n' => [1 => ['id']], 'meta.*.*' => [1 => ['id'], 2 => ['n']]],
    ];
    // PHP turns a declared `"2024"` into an integer as an array key, and a spared integer would not spare the string.
    yield 'a declared integer-like name' => [
        objectSchema(['meta' => $beside($integer, '2024')]),
        ['meta.*' => [1 => ['2024']]],
    ];
    yield 'a map without properties' => [
        objectSchema(['meta' => new Schema(types: [SchemaType::Object], additionalPropertiesSchema: $integer)]),
        [],
    ];
});

// Where no sweep runs, the schema is still reported: the doctor reported it `Ignored` before it was read, and reading it
// must not make it quieter. A root that is not an object, and a `query` parameter typed `object` or `array`, are the two
// places a schema is dropped whole, so the doctor also names what the rest of the field states.
it('leaves an additionalProperties schema unenforced where no sweep reads the schema', function (array $content, array $query, array $expected): void {
    assert(array_is_list($query));

    $set = RuleSetBuilder::for(operationWithInput(content: $content, query: $query, bodyRequired: false), new RuleSetOptions);

    expect($set->unenforced)->toBe($expected);
})->with(function (): Generator {
    $map = new Schema(types: [SchemaType::Object], additionalPropertiesSchema: new Schema(types: [SchemaType::Integer]));

    yield 'a body with no type and no property' => [
        ['application/json' => new Schema(additionalPropertiesSchema: new Schema(types: [SchemaType::Integer]))],
        [],
        ['additionalProperties' => ['The body itself']],
    ];
    yield 'an array body of maps' => [
        ['application/json' => new Schema(types: [SchemaType::Array], items: $map)],
        [],
        ['type' => ['The body itself'], 'items' => ['The body itself'], 'additionalProperties' => ['The body itself']],
    ];
    yield 'a query parameter typed object' => [
        [],
        [new QueryParameter('filter', new Schema(types: [SchemaType::Object], additionalPropertiesSchema: new Schema(types: [SchemaType::String])))],
        ['type' => ['`filter`'], 'additionalProperties' => ['`filter`']],
    ];
    yield 'a query parameter typed array of maps' => [
        [],
        [new QueryParameter('filters', new Schema(types: [SchemaType::Array], items: $map))],
        ['type' => ['`filters`'], 'items' => ['`filters`'], 'additionalProperties' => ['`filters`']],
    ];
});

// `additionalProperties: {}` allows any value, as `true` does: no value rule and no finding. A keyword nothing reads is
// an annotation here (its position is kept apart), so a value schema that only writes one is as open. At the root the
// wildcard that keeps every key in `validated()` asks nothing of the value.
it('reads an empty additionalProperties schema as an open object', function (Schema $value, bool $nested): void {
    $map = new Schema(types: [SchemaType::Object], additionalPropertiesSchema: $value);
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $nested ? objectSchema(['meta' => $map]) : $map]), new RuleSetOptions);

    expect($set->rules)->toBe($nested ? ['meta' => ['sometimes', 'array']] : ['*' => ['sometimes']])
        ->and($set->findings)->toBe([])
        ->and($set->unenforced)->toBe([]);
})->with(function (): Generator {
    $annotation = new Schema(ignored: ['description' => '#/components/schemas/Anything/additionalProperties/description']);

    foreach (['at the root' => false, 'nested' => true] as $where => $nested) {
        yield 'an empty schema, '.$where => [new Schema, $nested];
        yield 'an annotation alone, '.$where => [$annotation, $nested];
        // Where the empty schema is written (a `$ref` to a component) is not what it states.
        yield 'a $ref to an empty schema, '.$where => [new Schema(name: 'AnyValue', source: '#/components/schemas/AnyValue'), $nested];
    }
});

// The guard does not change what a declared key says, and the names it does not spare are the contract's: an undeclared
// required name is still asked for and judged by the wildcard, an empty value schema is an open object, and a name the
// guard cannot spare keeps the report.
it('keeps asking for a required name the properties do not declare, and judges its value by the wildcard', function (): void {
    $map = new Schema(
        types: [SchemaType::Object],
        properties: ['id' => new Schema(types: [SchemaType::Integer])],
        required: ['x'],
        additionalPropertiesSchema: new Schema(types: [SchemaType::String]),
    );
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $map]), new RuleSetOptions);

    expect($set->rules['x'])->toBe(['present'])
        ->and($set->undeclaredKeys)->toBe(['*' => [0 => ['id']]])
        ->and(implode("\n", $set->findings))->not->toContain('says nothing about the value');
});

it('reads an empty value schema beside declared properties as an open object', function (bool $nested): void {
    $map = new Schema(types: [SchemaType::Object], properties: ['id' => new Schema(types: [SchemaType::Integer])], additionalPropertiesSchema: new Schema);
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $nested ? objectSchema(['meta' => $map]) : $map]), new RuleSetOptions);

    expect(array_keys($set->rules))->toBe($nested ? ['meta', 'meta.id'] : ['id'])
        ->and($set->undeclaredKeys)->toBe([])
        ->and($set->unenforced)->toBe([])
        ->and(implode("\n", $set->findings))->not->toContain('additionalProperties');
})->with(['at the root' => [false], 'nested' => [true]]);

// Laravel replaces a `.` in a data key with a private placeholder and has no name for a `*`, so a declared name holding
// one cannot be told from an undeclared key by name: the values keep the report, each reason in its own words, the
// doctor's data names the keyword, and no value rule is written.
it('keeps reporting the values of a map beside a declared name the guard cannot spare', function (string $where, array $media, array $properties, string $sentence, ?string $dropped = null): void {
    assert(array_is_list($media));
    $map = new Schema(types: [SchemaType::Object], properties: $properties, additionalPropertiesSchema: new Schema(types: [SchemaType::Integer]));
    $nested = $where === 'nested';
    $content = array_fill_keys($media, $nested ? objectSchema(['meta' => $map]) : $map);
    $set = RuleSetBuilder::for(operationWithInput(content: $content), new RuleSetOptions);
    $label = $nested ? '`meta`' : 'The body itself';

    expect(array_values(array_filter($set->findings, static fn (string $finding): bool => str_contains($finding, 'other keys are not validated'))))
        ->toBe([str_replace('{body}', $nested ? '`meta`' : 'The body', $sentence)])
        // A name the rule set drops whole also leaves its type unenforced.
        ->and($set->unenforced)->toBe(['additionalProperties' => [$label], ...($dropped === null ? [] : ['type' => ['`'.($nested ? 'meta.' : '').$dropped.'`']])])
        ->and($set->undeclaredKeys)->toBe([])
        ->and(array_key_exists($nested ? 'meta.*' : '*', $set->rules))->toBeFalse()
        ->and(implode("\n", $set->findings))->not->toContain('states `additionalProperties`');
})->with(function (): Generator {
    $string = new Schema(types: [SchemaType::String]);
    $json = ['application/json'];
    $dotted = '{body} declares `a.b`, which Laravel cannot tell apart from an undeclared key, so the values of its other keys are not validated.';
    $star = '{body} declares `x*y`, which Laravel cannot tell apart from an undeclared key, so the values of its other keys are not validated.';

    yield 'a dotted name, JSON, at the root' => ['root', $json, ['a.b' => $string], $dotted];
    yield 'a dotted name, JSON, nested' => ['nested', $json, ['a.b' => $string], $dotted];
    yield 'a name holding a star, at the root' => ['root', $json, ['x*y' => $string], $star, 'x*y'];
    yield 'a name holding a star, nested' => ['nested', $json, ['x*y' => $string], $star, 'x*y'];
    // A form keeps the dot of a name inside brackets, and Laravel replaces it there.
    yield 'a dotted name nested in a form body' => ['nested', ['application/x-www-form-urlencoded'], ['a.b' => $string], $dotted];
    yield 'a name PHP delivers inside another, its head undeclared' => ['root', ['application/x-www-form-urlencoded'], ['page[size]' => $string],
        'A form delivers `page[size]` inside `page`, so an undeclared `page` can\'t be told apart from it, and the values of this body\'s other keys are not validated.'];
    yield 'a name PHP delivers inside another, its head declared too' => ['root', ['multipart/form-data'], ['page' => $string, 'page[size]' => $string],
        'A form delivers `page[size]` inside `page`, and the guard can only spare `page` whole, so an undeclared key under it (`page[evil]`) would not be judged, and the values of this body\'s other keys are not validated.'];
    yield 'a name a JSON and form body reads two ways' => ['root', ['application/json', 'application/x-www-form-urlencoded'], ['user.name' => $string],
        '`user.name` arrives as `user.name` from a JSON client and as `user_name` from a form client, and one rule set can\'t spare both, so the values of this body\'s other keys are not validated.', 'user.name'];
});

// A form-only root's name PHP delivers under one other name is spared under that name, so every other key is judged. An
// undeclared key that arrives under the same name is judged by the declared one's rules only, which is a constraint the
// value schema asked and the request drops: stated as unenforced, not as information.
it('spares the name a form delivers a declared name as, and says an undeclared key under it is not judged by the value schema', function (): void {
    $map = new Schema(
        types: [SchemaType::Object],
        properties: ['user.name' => new Schema(types: [SchemaType::String])],
        additionalPropertiesSchema: new Schema(types: [SchemaType::Integer]),
    );
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/x-www-form-urlencoded' => $map]), new RuleSetOptions);
    $stated = 'A form delivers `user.name` as `user_name`, so an undeclared `user_name` is judged by `user.name`\'s rules, not by the value schema.';

    expect($set->undeclaredKeys)->toBe(['*' => [0 => ['user_name']]])
        ->and($set->findings)->toContain($stated)
        ->and($set->information)->not->toContain($stated)
        ->and($set->unenforced)->toBe(['additionalProperties' => ['The body itself']])
        ->and($set->leavesUnenforced())->toBeTrue();
});

// A name a form never delivers (`[x]`) is sent by a JSON client only, and as written: spared as it is in a body that is
// JSON as well, and needing no sparing in a body that is only a form. One that holds a `.` (`[x.y]`) is the JSON dot's
// case: Laravel replaces the dot of the key the client sends with a placeholder, so the name cannot be spared.
it('spares a declared name no form delivers by the name a JSON client sends it under', function (string $name, array $media, array $spared): void {
    assert(array_is_list($media));
    $map = new Schema(types: [SchemaType::Object], properties: [$name => new Schema(types: [SchemaType::String])], additionalPropertiesSchema: new Schema(types: [SchemaType::String]));
    $set = RuleSetBuilder::for(operationWithInput(content: array_fill_keys($media, $map)), new RuleSetOptions);

    // A form client's value under a name PHP rewrites or drops is not checked, whichever way the JSON client is spared.
    expect(array_values($set->undeclaredKeys)[0] ?? [])->toBe($spared === [] ? [] : [0 => $spared])
        ->and($set->unenforced)->toBe([
            ...($spared === [] ? ['additionalProperties' => ['The body itself']] : []),
            ...(count($media) > 1 ? ['type' => ['`'.$name.'`']] : []),
        ]);
})->with([
    'JSON and a form' => ['[x]', ['application/json', 'application/x-www-form-urlencoded'], ['[x]']],
    'JSON only' => ['[x]', ['application/json'], ['[x]']],
    'a dotted one, JSON and a form' => ['[x.y]', ['application/json', 'application/x-www-form-urlencoded'], []],
    'a dotted one, JSON only' => ['[x.y]', ['application/json'], []],
]);

it('says why a declared name no form delivers cannot be spared when it holds a dot', function (): void {
    $map = new Schema(types: [SchemaType::Object], properties: ['[x.y]' => new Schema(types: [SchemaType::String])], additionalPropertiesSchema: new Schema(types: [SchemaType::String]));
    $set = RuleSetBuilder::for(operationWithInput(content: array_fill_keys(['application/json', 'application/x-www-form-urlencoded'], $map)), new RuleSetOptions);

    expect($set->findings)->toContain('The body declares `[x.y]`, which Laravel cannot tell apart from an undeclared key, so the values of its other keys are not validated.');
});

// An undeclared key PHP rewrites reaches the value schema under its new name: no constraint is lost, so it is
// information. A name that arrives under none needs no sparing and no fallback.
it('says an undeclared key a form rewrites is judged under its new name beside declared properties', function (array $media, int $informs): void {
    assert(array_is_list($media));
    $map = new Schema(types: [SchemaType::Object], properties: ['id' => new Schema(types: [SchemaType::String])], additionalPropertiesSchema: new Schema(types: [SchemaType::String]));
    $set = RuleSetBuilder::for(operationWithInput(content: array_fill_keys($media, $map)), new RuleSetOptions);
    $named = array_values(array_filter($set->findings, static fn (string $finding): bool => str_contains($finding, 'PHP rewrites')));

    expect($named)->toHaveCount($informs)
        ->and(array_values(array_intersect($named, $set->information)))->toBe($named)
        ->and($set->unenforced)->toBe([]);
})->with([
    'form-encoded' => [['application/x-www-form-urlencoded'], 1],
    'JSON and a form' => [['application/json', 'application/x-www-form-urlencoded'], 1],
    'JSON only' => [['application/json'], 0],
]);

// A query parameter shares the validated data with the body, so a wildcard at the body's root would judge the query's
// keys by the value schema too. The guard spares the keys the parameters arrive under (the head `page` of `page[size]`),
// beside the declared names, so the values are judged and a parameter keeps exactly its own rules.
it('judges the values of a root map beside query parameters, sparing the keys the parameters arrive under', function (array $properties, array $query, array $rules, array $spared): void {
    assert(array_is_list($query));
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => new Schema(types: [SchemaType::Object], properties: $properties, additionalPropertiesSchema: new Schema(types: [SchemaType::Integer]))],
        query: $query,
    ), new RuleSetOptions);

    expect($set->rules)->toEqual($rules)
        ->and($set->undeclaredKeys)->toBe(['*' => [0 => $spared]])
        ->and($set->unenforced)->toBe([])
        ->and(implode("\n", $set->findings))->not->toContain('additionalProperties');
})->with(function (): Generator {
    $integer = new Schema(types: [SchemaType::Integer]);

    yield 'a map root' => [
        [],
        [new QueryParameter('page', $integer)],
        ['*' => [new WholeNumber, 'numeric'], 'page' => ['sometimes', 'integer', 'numeric']],
        ['page'],
    ];
    yield 'a root with properties' => [
        ['id' => $integer],
        [new QueryParameter('page', $integer)],
        ['id' => ['sometimes', new WholeNumber, 'numeric'], '*' => [new WholeNumber, 'numeric'], 'page' => ['sometimes', 'integer', 'numeric']],
        ['id', 'page'],
    ];
    // The head, once: PHP delivers `page[size]` as `page.size`, and `page` itself is no key of the body.
    yield 'a rewritten query name' => [
        [],
        [new QueryParameter('page[size]', $integer), new QueryParameter('page[number]', $integer)],
        ['*' => [new WholeNumber, 'numeric'], 'page.size' => ['sometimes', 'integer', 'numeric'], 'page.number' => ['sometimes', 'integer', 'numeric']],
        ['page'],
    ];
    yield 'two parameters' => [
        [],
        [new QueryParameter('page', $integer), new QueryParameter('limit', $integer)],
        ['*' => [new WholeNumber, 'numeric'], 'page' => ['sometimes', 'integer', 'numeric'], 'limit' => ['sometimes', 'integer', 'numeric']],
        ['page', 'limit'],
    ];
});

// Nothing to spare is no guard: a root map with no query parameter keeps the plain wildcard, and an open object beside
// one keeps `'*' => ['sometimes']`, which asks nothing of any value.
it('keeps the plain wildcard where nothing is spared, and asks nothing of an open object beside a query parameter', function (): void {
    $integer = new Schema(types: [SchemaType::Integer]);
    $alone = RuleSetBuilder::for(operationWithInput(content: ['application/json' => new Schema(types: [SchemaType::Object], additionalPropertiesSchema: $integer)]), new RuleSetOptions);
    $open = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => new Schema(types: [SchemaType::Object])],
        query: [new QueryParameter('page', $integer)],
    ), new RuleSetOptions);

    expect($alone->rules)->toEqual(['*' => [new WholeNumber, 'numeric']])
        ->and($alone->undeclaredKeys)->toBe([])
        ->and($open->rules)->toBe(['*' => ['sometimes'], 'page' => ['sometimes', 'integer', 'numeric']])
        ->and($open->undeclaredKeys)->toBe([]);
});

// A nested map is not at risk from a query parameter, since its keys sit under a name of its own: no guard, no sparing.
it('does not guard a nested map beside a query parameter', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['meta' => new Schema(types: [SchemaType::Object], additionalPropertiesSchema: new Schema(types: [SchemaType::Integer]))])],
        query: [new QueryParameter('page', new Schema(types: [SchemaType::Integer]))],
    ), new RuleSetOptions);

    expect($set->rules['meta.*'])->toEqual([new WholeNumber, 'numeric'])
        ->and($set->undeclaredKeys)->toBe([]);
});

// A form delivers a key PHP rewrites (`a.b` as `a_b`, `a b` as `a_b`) under the rewritten name, and a map's keys are all
// undeclared, so the request cannot say which key the client meant. A JSON body keeps every key as sent.
it('says a form delivers a map key PHP rewrites under its rewritten name', function (array $mediaTypes, int $findings): void {
    assert(array_is_list($mediaTypes));
    $content = array_fill_keys($mediaTypes, new Schema(types: [SchemaType::Object], additionalPropertiesSchema: new Schema(types: [SchemaType::Integer])));
    $set = RuleSetBuilder::for(operationWithInput(content: $content), new RuleSetOptions);

    $named = array_values(array_filter($set->findings, static fn (string $finding): bool => str_contains($finding, 'PHP rewrites')));

    // Information, not a constraint left unenforced.
    expect($named)->toHaveCount($findings)
        ->and(array_values(array_intersect($named, $set->information)))->toBe($named);
})->with([
    'form-encoded' => [['application/x-www-form-urlencoded'], 1],
    'multipart' => [['multipart/form-data'], 1],
    'JSON and a form' => [['application/json', 'application/x-www-form-urlencoded'], 1],
    'JSON only' => [['application/json'], 0],
]);

// A finding that loses no constraint (a body key that echoes a `query` parameter, a name a form rewrites) is in the file
// and out of the build's "read a constraint they do not enforce" warning, which counts only what the request leaves
// unenforced: a body that is `{type: object}` states nothing the rule set fails to carry, and has no finding at all.
it('keeps the findings that lose no constraint out of the unenforced warning', function (array $content, array $query, bool $informs, bool $unenforced): void {
    assert(array_is_list($query));
    $set = RuleSetBuilder::for(operationWithInput(content: $content, query: $query), new RuleSetOptions);

    expect($set->leavesUnenforced())->toBe($unenforced)
        ->and($set->findings !== [])->toBe($informs || $unenforced);
})->with(function (): array {
    $integers = new Schema(types: [SchemaType::Integer]);
    $page = [new QueryParameter('page', $integers)];

    return [
        'an open object' => [['application/json' => new Schema(types: [SchemaType::Object])], [], false, false],
        'additionalProperties: true' => [['application/json' => new Schema(types: [SchemaType::Object], additionalProperties: true)], [], false, false],
        'a map of strings' => [['application/json' => new Schema(types: [SchemaType::Object], additionalPropertiesSchema: new Schema(types: [SchemaType::String]))], [], false, false],
        'an open object beside a query parameter' => [['application/json' => new Schema(types: [SchemaType::Object])], $page, true, false],
        // The guard spares the query parameter's key, so the values are validated and the one finding is the information
        // that a body key of that name is read from the query string.
        'a map beside a query parameter' => [['application/json' => new Schema(types: [SchemaType::Object], additionalPropertiesSchema: $integers)], $page, true, false],
        // The guard judges the values beside declared properties, so nothing is left unenforced there.
        'a map beside properties' => [['application/json' => new Schema(types: [SchemaType::Object], properties: ['id' => new Schema(types: [SchemaType::String])], additionalPropertiesSchema: new Schema(types: [SchemaType::String]))], [], false, false],
        // A name the guard cannot spare keeps the values reported.
        'a map beside a name the guard cannot spare' => [['application/json' => new Schema(types: [SchemaType::Object], properties: ['a.b' => $integers], additionalPropertiesSchema: $integers)], [], false, true],
    ];
});

// A finding that loses no constraint is said in the file and stays out of the build warning. Each row has that one
// finding and nothing else, so the request is not counted.
it('writes each finding that loses no constraint as information', function (Operation $operation, string $finding, ?RuleSetOptions $options = null): void {
    $set = RuleSetBuilder::for($operation, $options ?? new RuleSetOptions);
    $named = array_values(array_filter($set->findings, static fn (string $line): bool => str_contains($line, $finding)));

    expect($named)->toHaveCount(1)
        ->and(array_values(array_intersect($named, $set->information)))->toBe($named)
        ->and(array_intersect($named, $set->stricter))->toBe([])
        ->and($set->leavesUnenforced())->toBeFalse();
})->with(function (): array {
    $string = new Schema(types: [SchemaType::String]);
    $readOnlyId = new Schema(types: [SchemaType::Integer], readOnly: true);
    $boolean = new Schema(types: [SchemaType::Boolean]);
    $json = static fn (Schema $schema, string $method = 'post'): Operation => operationWithInput(
        method: $method,
        content: ['application/json' => $schema],
    );
    $deepObject = static fn (Schema $schema): Operation => operationWithInput(
        method: 'get',
        query: [new QueryParameter('filter', $schema, style: 'deepObject', explode: true)],
    );

    return [
        'readOnly and required at the top level' => [
            $json(objectSchema(['id' => $readOnlyId, 'name' => $string], ['id', 'name'])),
            '`id` is `readOnly` and required',
        ],
        'readOnly and required in a nested object' => [
            $json(objectSchema(['address' => objectSchema(['id' => $readOnlyId], ['id'])])),
            '`address.id` is `readOnly` and required',
        ],
        'two media types over one schema' => [
            operationWithInput(
                content: [
                    'application/json' => objectSchema(['name' => $string]),
                    'application/x-www-form-urlencoded' => objectSchema(['name' => $string]),
                ],
                bodyRequired: false,
            ),
            'over one schema, so one rule set covers them all',
        ],
        'the optional fields of a PUT' => [
            $json(objectSchema(['a' => $string, 'b' => $string], ['a']), 'put'),
            'A `PUT` whose schema leaves `b` optional',
        ],
        // A partial update is the standard reading of a `PATCH`, and an empty form is how a form writes `{}`.
        'a PATCH empties the required list' => [
            $json(objectSchema(['a' => $string], ['a']), 'patch'),
            'is read as empty here',
        ],
        'a required form body sent as an empty form' => [
            operationWithInput(content: ['application/x-www-form-urlencoded' => objectSchema(['a' => $string])]),
            'a form with a `Content-Type` and no field',
        ],
        // The property states nothing, so losing it loses nothing, as long as the object does not refuse undeclared keys.
        'an empty bracketed property of an open deepObject' => [
            $deepObject(objectSchema(['e[f]' => new Schema])),
            '`filter[e[f]]` is a property of a `query` parameter whose name holds a bracket',
        ],
        'a name required without being declared' => [
            $json(objectSchema(['a' => $string], ['a', 'b'])),
            'requires `b` without declaring it',
        ],
        'a name required without being declared in a closed body' => [
            $json(new Schema(types: [SchemaType::Object], properties: ['a' => $string], required: ['a', 'b'], additionalProperties: false)),
            'requires `b` without declaring it',
        ],
        'an untyped field' => [
            $json(objectSchema(['any' => new Schema])),
            '`any` states no type',
        ],
        'an untyped field with an example' => [
            $json(objectSchema(['any' => new Schema(examples: ['x'])])),
            '`any` states no type',
        ],
        // An annotation constrains nothing: a value of any shape is still accepted, in the contract and in the request.
        'an untyped field with a default' => [
            $json(objectSchema(['meta' => new Schema(ignored: ['default' => '#/paths/~1things/post/requestBody'])])),
            '`meta` states no type',
        ],
        'an untyped field that is deprecated' => [
            $json(objectSchema(['legacy' => new Schema(ignored: ['deprecated' => '#/paths/~1things/post/requestBody'])])),
            '`legacy` states no type',
        ],
        'an untyped field with a $defs and an $anchor' => [
            $json(objectSchema(['any' => new Schema(ignored: ['$defs' => '#/paths/~1things/post/requestBody', '$anchor' => '#/paths/~1things/post/requestBody'])])),
            '`any` states no type',
        ],
        // A client of a query string or a form writes a boolean as `1` or `0`, and a number as the text of its digits:
        // what the rule accepts is what such a client sends.
        'a query boolean' => [
            operationWithInput(method: 'get', query: [new QueryParameter('notify', $boolean)]),
            '`notify` is a boolean read from a query string',
        ],
        'a form boolean' => [
            operationWithInput(content: ['application/x-www-form-urlencoded' => objectSchema(['flag' => $boolean])], bodyRequired: false),
            '`flag` is a boolean read from a form body',
        ],
        'a boolean item of a deepObject list' => [
            $deepObject(objectSchema(['flags' => deepObjectArray($boolean)])),
            '`filter[flags][]` is a boolean read from a query string',
        ],
        'a boolean item of a deepObject list read as a comma list' => [
            $deepObject(objectSchema(['flags' => deepObjectArray($boolean)])),
            '`filter[flags][]` is a boolean read from a query string',
            new RuleSetOptions(DeepObjectArrays::Comma),
        ],
        'an untyped enum of integers in a query' => [
            operationWithInput(method: 'get', query: [new QueryParameter('mode', new Schema(enum: [1, 2, 3]))]),
            '`mode` states no type',
        ],
        'an untyped const in a form body' => [
            operationWithInput(content: ['application/x-www-form-urlencoded' => objectSchema(['mode' => new Schema(enum: [5])])], bodyRequired: false),
            '`mode` states no type',
        ],
        'an untyped enum of numbers and strings in a query' => [
            operationWithInput(method: 'get', query: [new QueryParameter('mode', new Schema(enum: [1, 'a', 2.5]))]),
            '`mode` states no type',
        ],
    ];
});

// The list of booleans of a deepObject says how a client writes it, and its item says what the rule accepts for one.
// Both are information, under either reading of an array there.
it('says a boolean item of a deepObject list as information beside the reading of the list', function (DeepObjectArrays $reading): void {
    $set = deepObjectRuleSet(objectSchema(['flags' => deepObjectArray(new Schema(types: [SchemaType::Boolean]))]), false, options: new RuleSetOptions($reading));

    expect($set->findings)->toHaveCount(2)
        ->and($set->information)->toBe($set->findings)
        ->and($set->unenforced)->toBe([])
        ->and($set->leavesUnenforced())->toBeFalse();
})->with([
    'brackets' => DeepObjectArrays::Brackets,
    'comma' => DeepObjectArrays::Comma,
]);

// The look-alikes of the findings above lose something, so they keep counting. These are controls: each reads like
// information and is not.
it('still counts a gap whose finding reads like information', function (Operation $operation, string $finding): void {
    $set = RuleSetBuilder::for($operation, new RuleSetOptions);
    $named = array_values(array_filter($set->findings, static fn (string $line): bool => str_contains($line, $finding)));

    expect($named)->toHaveCount(1)
        ->and(array_intersect($named, $set->information))->toBe([])
        ->and(array_intersect($named, $set->stricter))->toBe([])
        ->and($set->leavesUnenforced())->toBeTrue();
})->with(function (): array {
    $string = new Schema(types: [SchemaType::String]);
    $integer = new Schema(types: [SchemaType::Integer]);
    $avatar = new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: 'image/png');
    $json = static fn (Schema $schema): Operation => operationWithInput(content: ['application/json' => $schema]);

    return [
        // A multipart upload of a file meets `string` there and is refused.
        'two media types with a file part' => [
            operationWithInput(
                content: [
                    'application/json' => objectSchema(['avatar' => $avatar]),
                    'multipart/form-data' => objectSchema(['avatar' => $avatar]),
                ],
                bodyRequired: false,
            ),
            'A part the schema marks as a file is then read as a string',
        ],
        // A type of `null` alone is read as "states no type", and its rules accept any value.
        'type null alone' => [
            $json(objectSchema(['field' => new Schema(types: [SchemaType::Null])])),
            '`field` states no type',
        ],
        'more than one type' => [
            $json(objectSchema(['field' => new Schema(types: [SchemaType::String, SchemaType::Integer])])),
            '`field` declares more than one type',
        ],
        // `Rule::in()` compares `(string) $value`, so an untyped enumeration of numbers or booleans accepts `"1"` and
        // `true` for `1`: the enumeration is lost there, and the finding that says the field has no type counts.
        'an untyped enum of integers' => [
            $json(objectSchema(['field' => new Schema(enum: [1, 2, 3])])),
            '`field` states no type',
        ],
        'an untyped enum of booleans' => [
            $json(objectSchema(['field' => new Schema(enum: [true, false])])),
            '`field` states no type',
        ],
        'an untyped const' => [
            $json(objectSchema(['field' => new Schema(enum: [5])])),
            '`field` states no type',
        ],
        'an untyped enum of integers in an allOf branch' => [
            $json(objectSchema(['field' => new Schema(allOf: [new Schema(enum: [1, 2, 3])])])),
            '`field` states no type',
        ],
        'an untyped const in an allOf branch' => [
            $json(objectSchema(['field' => new Schema(allOf: [new Schema(enum: [5])])])),
            '`field` states no type',
        ],
        // A keyword the package does not read is written on a field with no type: the finding is the only place that
        // says it is not enforced.
        'an untyped field writing oneOf' => [
            $json(objectSchema(['field' => new Schema(ignored: ['oneOf' => '#/paths/~1things/post/requestBody'])])),
            '`field` states no type',
        ],
        'an untyped field writing oneOf through a $ref' => [
            fixtureOperation('untyped-field-ignored-keyword.yaml', 'untypedThroughRef'),
            '`filter` states no type',
        ],
        // The merge drops a branch's ignored keywords, so only the written schema still says `oneOf` was there.
        'an untyped field writing oneOf in an allOf branch' => [
            fixtureOperation('untyped-field-ignored-keyword.yaml', 'untypedInBranch'),
            '`filter` states no type',
        ],
        'an untyped field writing oneOf in the document itself' => [
            fixtureOperation('untyped-field-ignored-keyword.yaml', 'untypedDirect'),
            '`filter` states no type',
        ],
    ];
});

// An untyped field with a bound is said to state no type, and the bound's own finding keeps the request counted.
it('still counts the bound of a field that states no type', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema([
        'field' => new Schema(minLength: 3),
    ])]), new RuleSetOptions);
    $counted = array_values(array_diff($set->findings, $set->information, $set->stricter));

    expect($set->information)->toHaveCount(1)
        ->and($set->information[0])->toContain('`field` states no type')
        ->and($counted)->toHaveCount(1)
        ->and($counted[0])->toContain('minLength')
        ->and($set->leavesUnenforced())->toBeTrue();
});

// The label of a finding is the rule key, so a property named `address.id` and the `id` of an `address` object get the
// same sentence: one is information, the other a gap, and the gap is still counted.
it('still counts a gap whose sentence is information on another field', function (Schema $nested): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema([
        'address.id' => new Schema,
        'address' => objectSchema(['id' => $nested]),
    ])]), new RuleSetOptions);

    expect($set->information)->toHaveCount(1)
        ->and(array_count_values($set->findings)[$set->information[0]])->toBe(2)
        ->and($set->leavesUnenforced())->toBeTrue();
})->with([
    'an enum of integers' => [new Schema(enum: [1, 2])],
    'a oneOf the package does not read' => [new Schema(ignored: ['oneOf' => '#/paths/~1things/post/requestBody'])],
]);

// The finding of a name required without being declared is information, but a value schema the guard cannot spare is
// lost beside it, and the finding that says so keeps the request counted.
it('still counts a gap whose finding reads like information, beside a value schema the guard cannot spare', function (): void {
    $integer = new Schema(types: [SchemaType::Integer]);
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => new Schema(
        types: [SchemaType::Object],
        properties: ['a.b' => $integer],
        required: ['c'],
        additionalPropertiesSchema: $integer,
    )]), new RuleSetOptions);
    $counted = array_values(array_diff($set->findings, $set->information, $set->stricter));

    expect($set->leavesUnenforced())->toBeTrue()
        ->and(implode(' ', $counted))->toContain('the values of its other keys are not validated')
        ->and($set->findings)->toContain('The body requires `c` without declaring it under `properties`, so the request asks for the key and says nothing about the value.');
});

// A body closed to every key has none for a client to send, so there is nothing to say about the keys it may send and no
// wildcard to keep them.
it('says nothing about the keys of a body that is closed and declares no property', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => new Schema(types: [SchemaType::Object], additionalProperties: false)],
        query: [new QueryParameter('page', new Schema(types: [SchemaType::Integer]))],
    ), new RuleSetOptions);

    expect($set->rules)->toBe(['page' => ['sometimes', 'integer', 'numeric']])
        ->and($set->findings)->toBe([])
        ->and($set->leavesUnenforced())->toBeFalse();
});

// `validationData()` reads a `query` parameter's key from the query string and drops it from the body, so a body key of
// that name is never read from the body: the finding names the key the value arrives under, never the parameter's
// written name (`page`, not `page[size]`).
it('says a map key named like a query parameter is read from the query string', function (string $parameter, string $key, bool $declared): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => new Schema(
            types: [SchemaType::Object],
            properties: $declared ? ['id' => new Schema(types: [SchemaType::String])] : [],
            additionalPropertiesSchema: new Schema(types: [SchemaType::String]),
        )],
        query: [new QueryParameter($parameter, new Schema(types: [SchemaType::Integer]))],
    ), new RuleSetOptions);
    $named = array_values(array_filter($set->findings, static fn (string $finding): bool => str_contains($finding, 'read from the query string')));

    // Information: the key is dropped from the body before it is validated, so no constraint is lost.
    expect($named)->toHaveCount(1)
        ->and($named[0])->toContain('`'.$key.'`')
        ->and($named[0])->not->toContain('page[size]')
        ->and(array_values(array_intersect($named, $set->information)))->toBe($named);
})->with([
    'a plain name' => ['page', 'page', false],
    'a bracketed name' => ['page[size]', 'page', false],
    'a plain name beside declared properties' => ['page', 'page', true],
]);

it('says nothing about a query key for an object body that declares its properties', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['name' => new Schema(types: [SchemaType::String])])],
        query: [new QueryParameter('page', new Schema(types: [SchemaType::Integer]))],
    ), new RuleSetOptions);

    expect(implode("\n", $set->findings))->not->toContain('read from the query string');
});

// A cut of a recursion through a map's values is a map that is empty, not a list that is: the finding names which, and a
// list's cut keeps its own sentence.
it('says an empty map passes at the cut of a recursion', function (): void {
    $position = '#/components/schemas/Node';
    $selfMap = new Schema(
        name: 'Node',
        types: [SchemaType::Object],
        maxDepth: 1,
        source: $position,
        additionalPropertiesSchema: Schema::recursion($position, 'Node'),
    );

    $finding = implode("\n", RuleSetBuilder::for(operationWithInput(content: ['application/json' => $selfMap]), new RuleSetOptions)->findings);

    expect($finding)->toContain('An empty map of `Node` passes')
        ->and($finding)->not->toContain('An empty list');
});

// A form carries text, so a map of integers keeps the loose `integer` there as any integer field does, and a JSON-only
// body keeps its type.
it('keeps the loose scalar rules for the values of a form map', function (string $mediaType, array $rules): void {
    $set = RuleSetBuilder::for(operationWithInput(content: [$mediaType => new Schema(
        types: [SchemaType::Object],
        additionalPropertiesSchema: new Schema(types: [SchemaType::Integer]),
    )]), new RuleSetOptions);

    expect($set->rules)->toEqual(['*' => $rules]);
})->with([
    'form-encoded' => ['application/x-www-form-urlencoded', ['integer', 'numeric']],
    'multipart' => ['multipart/form-data', ['integer', 'numeric']],
    'JSON only' => ['application/json', [new WholeNumber, 'numeric']],
]);

it('says why a field got no type rule at all', function (Schema $schema, string $reason): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['field' => $schema])],
    ), new RuleSetOptions);

    expect(implode('', $set->findings))->toContain($reason);
})->with([
    'a union' => [new Schema(types: [SchemaType::String, SchemaType::Integer]), 'declares more than one type'],
    'no type at all' => [new Schema, 'states no type'],
]);

// The root goes through the same sweep a field does.
it('names a keyword written on the body itself', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => new Schema(
        types: [SchemaType::Object],
        enum: [['a' => 1]],
    )]), new RuleSetOptions);

    expect(implode('', $set->findings))->toContain('The body itself states `enum`');
});

// `required` naming a key `properties` does not declare is legal OpenAPI: the
// key must be present, any value. Presence is the whole of what the contract
// states about it, so presence is the whole rule, and a finding says why the
// rule set knows nothing else about it.
it('requires a key the schema requires without declaring it', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(
            ['title' => new Schema(types: [SchemaType::String])],
            ['title', 'ghost'],
        )],
    ), new RuleSetOptions);

    expect($set->rules)->toBe([
        'title' => ['present', 'string'],
        'ghost' => ['present'],
    ])->and(implode('', $set->findings))->toContain('requires `ghost` without declaring it');
});

// `*` is the validator's wildcard in a rule key and has no escape, so a rule
// keyed with one would apply to keys the contract never declared. Short by a
// field rather than wrong about one.
it('reports a field name Laravel would read as a wildcard', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema([
            'a*b' => new Schema(types: [SchemaType::String]),
            'plain' => new Schema(types: [SchemaType::String]),
        ])],
        query: [new QueryParameter('page*', new Schema(types: [SchemaType::Integer]))],
    ), new RuleSetOptions);

    expect(array_keys($set->rules))->toBe(['plain'])
        ->and(implode('', $set->findings))->toContain('`a*b` carries a `*`')
        ->and(implode('', $set->findings))->toContain('`page*` carries a `*`');
});

// The same report for a name `required` lists without declaring it: a key
// carrying `*` would be a wildcard that never fires, so no rule is emitted.
it('reports an undeclared required name Laravel would read as a wildcard', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(
        ['plain' => new Schema(types: [SchemaType::String])],
        ['plain', 'a*b'],
    )]), new RuleSetOptions);

    expect(array_keys($set->rules))->toBe(['plain'])
        ->and(implode('', $set->findings))->toContain('`a*b` carries a `*`')
        ->and(implode('', $set->findings))->not->toContain('requires `a*b`');
});

it('says the rule set is complete when it is', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(
            ['name' => new Schema(types: [SchemaType::String])],
            ['name'],
        )],
    ), new RuleSetOptions);

    expect($set->findings)->toBe([]);
});

// A `PUT` cannot fill an absent field from a schema default, so the class names
// the seam a project writing replacement semantics would override.
it('names update() on a PUT whose schema leaves a property optional', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'put',
        content: ['application/json' => objectSchema(
            [
                'title' => new Schema(types: [SchemaType::String]),
                'subtitle' => new Schema(types: [SchemaType::String]),
            ],
            ['title'],
        )],
    ), new RuleSetOptions);

    expect(implode('', $set->findings))->toContain('Override `update()`')
        ->and(implode('', $set->findings))->toContain('`subtitle`');
});

// Laravel reads an unescaped dot in a rule key as nesting, so a literal
// `user.name` would generate rules for a `name` key inside a `user` object the
// contract never declared.
it('escapes a dot in a property name', function (): void {
    expect(array_keys(rulesFor(['user.name' => new Schema(types: [SchemaType::String])])))
        ->toBe(['user\\.name']);
});

it('reports a body whose own schema is not an object', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => new Schema(types: [SchemaType::String])],
    ), new RuleSetOptions);

    expect($set->rules)->toBe([])
        ->and(implode('', $set->findings))->toContain('is not an object');
});

/*
 * Part 3: what a file part becomes, as strings. `GeneratedRequestTest` is the
 * proof that Laravel reads these the way the contract meant.
 */

/**
 * The rules and findings of one multipart property.
 *
 * @param  array<int, string>  $mediaTypes
 * @return array{0: array<string, list<string|InRule|MultipleOf|NullOrAbsent|WholeNumber>>, 1: string}
 */
function filePartRules(Schema $part, bool $required = true, array $mediaTypes = ['multipart/form-data'], string $method = 'post'): array
{
    $set = RuleSetBuilder::for(operationWithInput(
        method: $method,
        content: array_fill_keys($mediaTypes, objectSchema(['avatar' => $part], $required ? ['avatar'] : [])),
    ), new RuleSetOptions);

    return [$set->rules, implode("\n", $set->findings)];
}

it('reads a file part as file, not string', function (): void {
    [$rules] = filePartRules(new Schema(types: [SchemaType::String], isFilePart: true));

    expect($rules['avatar'])->toBe(['required', 'file']);
});

// A file part keeps `present_with` rather than `required`: the swap to `required` fires on `present` alone, and
// `required_with` would let a blank sibling trigger nothing. What refuses an empty slot is `file`, after it.
it('asks for a required file part of an optional body with present_with naming the other parts', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['multipart/form-data' => objectSchema([
            'avatar' => new Schema(types: [SchemaType::String], isFilePart: true),
            'caption' => new Schema(types: [SchemaType::String]),
            'alt' => new Schema(types: [SchemaType::String]),
        ], ['avatar', 'caption'])],
        bodyRequired: false,
    ), new RuleSetOptions);

    expect($set->rules)->toBe([
        'avatar' => ['present_with:caption,alt', 'file'],
        'caption' => ['present_with:avatar,alt', 'string'],
        'alt' => ['sometimes', 'string'],
    ]);
});

it('reads the types of a file part from contentMediaType', function (?string $declared, array $expected): void {
    [$rules] = filePartRules(new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: $declared));

    expect($rules['avatar'])->toBe(['required', 'file', ...$expected]);
})->with([
    'none' => [null, []],
    'a type' => ['image/png', ['mimetypes:image/png']],
    'a wildcard' => ['image/*', ['mimetypes:image/*']],
    'parameters dropped, lower case' => ['Image/PNG; charset=binary', ['mimetypes:image/png']],
    'any bytes' => ['application/octet-stream', []],
    'the any-type wildcard' => ['*/*', []],
]);

// A query string carries no file, so a parameter is never read as one, whatever the
// body of the same operation is.
it('does not read a query parameter as a file in a multipart operation', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['multipart/form-data' => objectSchema(['a' => new Schema(types: [SchemaType::String])])],
        query: [new QueryParameter('f', new Schema(types: [SchemaType::String], isFilePart: true))],
    ), new RuleSetOptions);

    expect($set->rules['f'])->toBe(['sometimes', 'string']);
});

it('reads a file part with no type at 3.1 as a file', function (): void {
    [$rules] = filePartRules(new Schema(isFilePart: true, contentMediaType: 'image/png'));

    expect($rules['avatar'])->toBe(['required', 'file', 'mimetypes:image/png']);
});

// Laravel's `max` takes a decimal, so a byte ceiling is exact: 2500 bytes over
// 1024 is `2.44140625`, which has a finite expansion whatever the count.
it('turns maxLength on a file into an exact decimal of kilobytes', function (int $bytes, string $rule): void {
    [$rules] = filePartRules(new Schema(types: [SchemaType::String], isFilePart: true, maxLength: $bytes));

    expect($rules['avatar'])->toBe(['required', 'file', $rule]);
})->with([
    'exactly one kilobyte' => [1024, 'max:1'],
    'two kilobytes' => [2048, 'max:2'],
    'between two and three' => [2500, 'max:2.44140625'],
    'under a kilobyte' => [500, 'max:0.48828125'],
]);

it('reports the minimum size of a file, which no rule carries', function (): void {
    [, $findings] = filePartRules(new Schema(types: [SchemaType::String], isFilePart: true, minLength: 10));

    expect($findings)->toContain('`avatar` states `minLength`');
});

/*
 * `encoding.<part>.contentType`: what narrows a file part, ahead of `contentMediaType`.
 *
 * Only a top-level part of a multipart body is read, by the name the contract writes. A part the body does not read as
 * a file (a non-file part, a mixed body, a form) is reported unless its type is OpenAPI's default for it, and the
 * document's own faults (a part the schema does not declare) go in the generated file alone.
 *
 * This body is built by hand, so it holds every version's default. The tests after this one give the document's own
 * version's.
 */
it('narrows a file part from encoding', function (
    array $properties,
    array $encoding,
    array $mediaTypes,
    array $rules,
    array $says,
    array $unenforced,
    ?array $formEncoding = null,
): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: array_fill_keys($mediaTypes, objectSchema($properties)),
        encoding: ['multipart/form-data' => $encoding, 'application/x-www-form-urlencoded' => $formEncoding ?? $encoding],
    ), new RuleSetOptions);
    $findings = implode("\n", $set->findings);

    expect($set->rules)->toBe($rules)
        ->and($set->unenforced)->toEqual($unenforced)
        ->and($findings)->not->toContain('`encoding.<part>.contentType` beside the body is not read');

    foreach ($says as $sentence) {
        expect($findings)->toContain($sentence);
    }
})->with(function (): array {
    $file = new Schema(types: [SchemaType::String], isFilePart: true);
    $gif = new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: 'image/gif');
    $text = new Schema(types: [SchemaType::String]);
    $multipart = ['multipart/form-data'];

    return [
        'a list' => [['avatar' => $file], ['avatar' => 'image/png, image/jpeg'], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/png,image/jpeg']], ['A `mimetypes` rule'], []],
        'a single type' => [['avatar' => $file], ['avatar' => 'image/png'], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/png']], [], []],
        'a wildcard' => [['avatar' => $file], ['avatar' => 'image/*'], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/*']], [], []],
        'parameters, case and spaces dropped' => [['avatar' => $file], ['avatar' => ' Image/PNG; q=0.8 ,image/jpeg;q=0.5'], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/png,image/jpeg']], [], []],
        'a type written twice' => [['avatar' => $file], ['avatar' => 'image/png, IMAGE/png;q=0.5, image/jpeg'], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/png,image/jpeg']], [], []],
        'any bytes in a list' => [['avatar' => $file], ['avatar' => 'image/png, application/octet-stream'], $multipart,
            ['avatar' => ['sometimes', 'file']], [], []],
        'the any-type wildcard in a list' => [['avatar' => $file], ['avatar' => '*/*; q=0.1, image/png'], $multipart,
            ['avatar' => ['sometimes', 'file']], [], []],
        'any bytes beside a text type' => [['avatar' => $file], ['avatar' => 'text/csv, application/octet-stream'], $multipart,
            ['avatar' => ['sometimes', 'file']], [], []],
        'a text type in a list' => [['avatar' => $file], ['avatar' => 'image/png, text/csv'], $multipart,
            ['avatar' => ['sometimes', 'file']],
            ['The `encoding` of `avatar` declares `contentType: image/png, text/csv`, and no `mimetypes` rule is emitted for it',
                'a rule listing it would refuse every real file of that type'],
            ['encoding' => ['`avatar`']]],
        'a text wildcard, which Laravel matches' => [['avatar' => $file], ['avatar' => 'image/png, Text/*'], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/png,text/*']], [], []],
        'no contentType, so contentMediaType applies' => [['avatar' => $gif], [], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/gif']], [], []],
        'a contentType for another part, so contentMediaType applies' => [['avatar' => $gif, 'note' => $text], ['note' => 'text/plain'], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/gif'], 'note' => ['sometimes', 'string']], [], []],
        'a blank contentType, so contentMediaType applies' => [['avatar' => $gif], ['avatar' => ' , '], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/gif']], [], []],
        'encoding over contentMediaType' => [['avatar' => $gif], ['avatar' => 'image/png'], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/png']], [], []],
        'encoding over contentMediaType, though it is looser' => [['avatar' => $gif], ['avatar' => 'application/octet-stream'], $multipart,
            ['avatar' => ['sometimes', 'file']], [], []],
        'encoding over a contentMediaType no rule can match' => [
            ['avatar' => new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: 'text/csv')],
            ['avatar' => 'image/png'], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/png']], [], []],
        'an array of files' => [
            ['avatar' => new Schema(types: [SchemaType::Array], items: $gif)],
            ['avatar' => 'image/png'], $multipart,
            ['avatar' => ['sometimes', 'array', 'list'], 'avatar.*' => ['file', 'mimetypes:image/png']], [], []],
        'an array of non-files' => [
            ['tags' => new Schema(types: [SchemaType::Array], items: $text)],
            ['tags' => 'image/png'], $multipart,
            ['tags' => ['sometimes', 'array', 'list'], 'tags.*' => ['string']],
            ['The `encoding` of `tags` declares `contentType: image/png`'], ['encoding' => ['`tags`']]],
        'a non-file part' => [['name' => $text], ['name' => 'image/png'], $multipart,
            ['name' => ['sometimes', 'string']],
            ['The `encoding` of `name` declares `contentType: image/png`', 'not a file part'], ['encoding' => ['`name`']]],
        'a nested object, which is a part of its own' => [
            ['meta' => objectSchema(['doc' => $file])], ['meta' => 'image/png'], $multipart,
            ['meta' => ['sometimes', 'array'], 'meta.doc' => ['sometimes', 'file']],
            ['The `encoding` of `meta` declares `contentType: image/png`'], ['encoding' => ['`meta`']]],
        'a nested part is not named by its own name' => [
            ['meta' => objectSchema(['doc' => $file])], ['doc' => 'image/png'], $multipart,
            ['meta' => ['sometimes', 'array'], 'meta.doc' => ['sometimes', 'file']],
            ['`encoding` names `doc`, which the body does not declare'], []],
        'a part the schema does not declare' => [['avatar' => $file], ['avatar' => 'image/png', 'ghost' => 'image/png'], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/png']],
            ['`encoding` names `ghost`, which the body does not declare'], []],
        'the defaults OpenAPI gives, spelled out' => [
            [
                'data' => objectSchema([]),
                'note' => $text,
                'count' => new Schema(types: [SchemaType::Integer]),
                'tags' => new Schema(types: [SchemaType::Array], items: $text),
                'rows' => new Schema(types: [SchemaType::Array], items: objectSchema([])),
                'doc' => $file,
            ],
            ['data' => 'application/json; charset=utf-8', 'note' => 'text/plain', 'count' => 'Text/Plain', 'tags' => 'text/plain', 'rows' => 'application/json', 'doc' => 'application/octet-stream'],
            $multipart,
            ['data' => ['sometimes', 'array'], 'note' => ['sometimes', 'string'], 'count' => ['sometimes', 'integer', 'numeric'],
                'tags' => ['sometimes', 'array', 'list'], 'tags.*' => ['string'], 'rows' => ['sometimes', 'array', 'list'], 'rows.*' => ['array'],
                'doc' => ['sometimes', 'file']],
            [], []],
        'an object is not given a primitive default' => [['data' => objectSchema([])], ['data' => 'text/plain'], $multipart,
            ['data' => ['sometimes', 'array']], ['The `encoding` of `data` declares `contentType: text/plain`'], ['encoding' => ['`data`']]],
        'a default beside another type is not the default' => [['note' => $text], ['note' => 'text/plain, image/png'], $multipart,
            ['note' => ['sometimes', 'string']], ['The `encoding` of `note` declares'], ['encoding' => ['`note`']]],
        'a plain part in a form' => [['name' => $text], ['name' => 'text/csv'], ['application/x-www-form-urlencoded'],
            ['name' => ['sometimes', 'string']],
            ['The `encoding` of `name` declares `contentType: text/csv`', 'it is not a file part'], ['encoding' => ['`name`']]],
        'a file part in a form' => [['avatar' => $file], ['avatar' => 'image/png'], ['application/x-www-form-urlencoded'],
            ['avatar' => ['sometimes', 'string']],
            ['The `encoding` of `avatar` declares `contentType: image/png`', 'a form-encoded body is read as text'],
            ['encoding' => ['`avatar`'], 'format' => ['`avatar`']]],
        'a file part in a mixed body' => [['avatar' => $file], ['avatar' => 'image/png'], ['multipart/form-data', 'application/json'],
            ['avatar' => ['sometimes', 'string']],
            ['The `encoding` of `avatar` declares `contentType: image/png`', 'the body is also JSON, which reads a file part as a string'],
            ['encoding' => ['`avatar`'], 'format' => ['`avatar`']]],
        'a plain part in a mixed body' => [['name' => $text], ['name' => 'image/png'], ['multipart/form-data', 'application/json'],
            ['name' => ['sometimes', 'string']],
            ['The `encoding` of `name` declares `contentType: image/png`', 'it is not a file part'], ['encoding' => ['`name`']]],
        // The two media types `encoding` applies to are read in a fixed order, multipart first. A part is read as a
        // file only when the body is multipart alone, and then the form-encoded one is not read at all.
        'a part written under both, in a multipart body alone' => [['avatar' => $file], ['avatar' => 'image/png'], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/png']], [], [], ['avatar' => 'image/gif']],
        'a part written under both, in a body that is both' => [
            ['avatar' => $file], ['avatar' => 'image/png'], ['multipart/form-data', 'application/x-www-form-urlencoded'],
            ['avatar' => ['sometimes', 'string']],
            ['The `encoding` of `avatar` declares `contentType: image/png, image/gif`'],
            ['encoding' => ['`avatar`'], 'format' => ['`avatar`']], ['avatar' => 'image/gif']],
        'a part written under both with the default, in a body that is both' => [
            ['note' => $text], ['note' => 'text/plain'], ['multipart/form-data', 'application/x-www-form-urlencoded'],
            ['note' => ['sometimes', 'string']], [], [], ['note' => 'Text/Plain; charset=utf-8']],
        'a part written under both, one of them not the default' => [
            ['note' => $text], ['note' => 'text/plain'], ['multipart/form-data', 'application/x-www-form-urlencoded'],
            ['note' => ['sometimes', 'string']],
            ['The `encoding` of `note` declares `contentType: text/plain, image/png`'], ['encoding' => ['`note`']], ['note' => 'image/png']],
        // The specification says one comma-separated string. A YAML list or a number is a fault in the document, said
        // in the generated file, and read as nothing: never dropped quietly, never turned into a rule.
        'a contentType written as a YAML list' => [['avatar' => $file], ['avatar' => ['image/png', 'image/jpeg']], $multipart,
            ['avatar' => ['sometimes', 'file']],
            ['`encoding` writes a `contentType` for `avatar` that is not a string: that is a fault in the document, and nothing is read from it'],
            []],
        'a contentType written as a number' => [['avatar' => $file], ['avatar' => 5], $multipart,
            ['avatar' => ['sometimes', 'file']],
            ['`encoding` writes a `contentType` for `avatar` that is not a string'], []],
        'a contentType that is not a string, over a contentMediaType' => [['avatar' => $gif], ['avatar' => ['image/png']], $multipart,
            ['avatar' => ['sometimes', 'file', 'mimetypes:image/gif']],
            ['`encoding` writes a `contentType` for `avatar` that is not a string'], []],
        'a contentType that is not a string, on a part the schema does not declare' => [['avatar' => $file], ['ghost' => ['image/png']], $multipart,
            ['avatar' => ['sometimes', 'file']],
            ['`encoding` names `ghost`, which the body does not declare'], []],
        'JSON, where encoding does not apply' => [['avatar' => $file], ['avatar' => 'image/png'], ['application/json'],
            ['avatar' => ['sometimes', 'string']], [], ['format' => ['`avatar`']]],
    ];
});

/**
 * The `encoding` finding and the `encoding` entry of `unenforced` a part leaves under one version's table.
 *
 * @param  array<string, Schema>  $properties
 * @param  list<string>  $mediaTypes
 * @param  array<string, string>  $encoding  part, then its `contentType`
 * @return array{0: bool, 1: bool} whether the finding was written, and whether `encoding` is left unenforced
 */
function encodingReportedWith(?EncodingDefaults $table, array $properties, array $mediaTypes, array $encoding): array
{
    $set = RuleSetBuilder::for(operationWithInput(
        content: array_fill_keys($mediaTypes, objectSchema($properties)),
        encoding: ['multipart/form-data' => $encoding, 'application/x-www-form-urlencoded' => $encoding],
        encodingDefaults: $table,
    ), new RuleSetOptions);

    $part = array_key_first($encoding);

    return [
        str_contains(implode("\n", $set->findings), 'The `encoding` of `'.$part.'` declares'),
        in_array('`'.$part.'`', $set->unenforced['encoding'] ?? [], true),
    ];
}

// A part's default `contentType` is the one its document's own version gives it, so a type is silent only where that
// version names it. Each row runs under 3.0.4's table and 3.1.1's, as the strategies hand them.
it('reports a contentType that is not a default of the document version', function (
    Schema $part,
    string $contentType,
    array $mediaTypes,
    bool $reportedAt30,
    bool $reportedAt31,
): void {
    assert(array_is_list($mediaTypes));

    foreach ([[(new OpenApi30Strategy)->encodingDefaults(), $reportedAt30], [(new OpenApi31Strategy)->encodingDefaults(), $reportedAt31]] as [$table, $reported]) {
        expect(encodingReportedWith($table, ['part' => $part], $mediaTypes, ['part' => $contentType]))
            ->toBe([$reported, $reported]);
    }
})->with(function (): array {
    $form = ['application/x-www-form-urlencoded'];
    $mixed = ['multipart/form-data', 'application/json'];
    $multipart = ['multipart/form-data'];
    $typedFile = new Schema(types: [SchemaType::String], isFilePart: true);
    $text = new Schema(types: [SchemaType::String]);
    $byte = new Schema(types: [SchemaType::String], format: 'byte');
    $integer = new Schema(types: [SchemaType::Integer]);

    return [
        'a typed file part written text/plain, in a form' => [$typedFile, 'text/plain', $form, true, false],
        'a typed file part written text/plain, in a mixed body' => [$typedFile, 'text/plain', $mixed, true, false],
        'a typed file part written application/octet-stream, in a form' => [$typedFile, 'application/octet-stream', $form, false, true],
        'a plain string written application/octet-stream' => [$text, 'application/octet-stream', $multipart, true, false],
        // Until a 3.1 string's `contentEncoding` is read, its row holds both types: 3.1.1 gives such a string
        // `application/octet-stream`, and the part is told from a plain one by nothing the rule set sees.
        'a plain string written text/plain' => [$text, 'text/plain', $multipart, false, false],
        'an integer written both types' => [$integer, 'text/plain, application/octet-stream', $multipart, true, true],
        'an integer written text/plain' => [$integer, 'text/plain', $multipart, false, false],
        'a byte string written application/octet-stream' => [$byte, 'application/octet-stream', $multipart, false, false],
        'a byte string written text/plain' => [$byte, 'text/plain', $multipart, true, false],
        'a file part with no type written text/plain' => [new Schema(isFilePart: true), 'text/plain', $form, true, true],
        'a file part with no type written application/octet-stream' => [new Schema(isFilePart: true), 'application/octet-stream', $form, false, false],
        'an array of integers written application/octet-stream' => [new Schema(types: [SchemaType::Array], items: $integer), 'application/octet-stream', $multipart, true, true],
        'an array of byte strings written application/octet-stream' => [new Schema(types: [SchemaType::Array], items: $byte), 'application/octet-stream', $multipart, false, false],
        'an object written application/json' => [objectSchema([]), 'application/json', $multipart, false, false],
        'a part with no type, no file, written application/octet-stream' => [new Schema, 'application/octet-stream', $multipart, false, false],
    ];
});

// The card's own case: a 3.0 binary part's `text/plain` is not its default, in a form and a mixed body (where it used
// to read as a default) and in a multipart body alone (where it was already reported, since the request reads the part
// as a file and no `mimetypes` rule matches a text type). At 3.1 the three differ on purpose: 3.1.1 gives a
// `type: string` file part `text/plain`, so a form or a mixed body is silent on it and reports `application/octet-stream`,
// while a multipart body alone reads the part as a file, where `application/octet-stream` means any bytes.
it('reports a 3.0 binary part written text/plain in every body', function (
    array $mediaTypes,
    string $contentType,
    bool $reportedAt30,
    bool $reportedAt31,
): void {
    assert(array_is_list($mediaTypes));

    $file = new Schema(types: [SchemaType::String], isFilePart: true);

    foreach ([[(new OpenApi30Strategy)->encodingDefaults(), $reportedAt30], [(new OpenApi31Strategy)->encodingDefaults(), $reportedAt31]] as [$table, $reported]) {
        expect(encodingReportedWith($table, ['avatar' => $file], $mediaTypes, ['avatar' => $contentType]))
            ->toBe([$reported, $reported]);
    }
})->with([
    'a form, text/plain' => [['application/x-www-form-urlencoded'], 'text/plain', true, false],
    'a mixed body, text/plain' => [['multipart/form-data', 'application/json'], 'text/plain', true, false],
    'a multipart body alone, text/plain' => [['multipart/form-data'], 'text/plain', true, true],
    'a form, application/octet-stream' => [['application/x-www-form-urlencoded'], 'application/octet-stream', false, true],
    'a mixed body, application/octet-stream' => [['multipart/form-data', 'application/json'], 'application/octet-stream', false, true],
    'a multipart body alone, application/octet-stream' => [['multipart/form-data'], 'application/octet-stream', false, false],
]);

// A body built by hand names no version, so it holds both defaults of each kind of part and reports nothing a version
// could call one. The exception is a file part with no `type`: every version gives it `application/octet-stream`.
it('keeps the widest defaults for a request body built by hand', function (
    Schema $part,
    string $contentType,
    array $mediaTypes,
    bool $reported,
): void {
    assert(array_is_list($mediaTypes));

    expect(encodingReportedWith(null, ['part' => $part], $mediaTypes, ['part' => $contentType]))
        ->toBe([$reported, $reported]);
})->with(function (): array {
    $form = ['application/x-www-form-urlencoded'];
    $multipart = ['multipart/form-data'];

    return [
        'application/octet-stream on a plain string' => [new Schema(types: [SchemaType::String]), 'application/octet-stream', $multipart, false],
        'application/octet-stream on an integer' => [new Schema(types: [SchemaType::Integer]), 'application/octet-stream', $multipart, false],
        'text/plain on a typed file part' => [new Schema(types: [SchemaType::String], isFilePart: true), 'text/plain', $form, false],
        'application/octet-stream on a typed file part' => [new Schema(types: [SchemaType::String], isFilePart: true), 'application/octet-stream', $form, false],
        'text/plain on a byte string' => [new Schema(types: [SchemaType::String], format: 'byte'), 'text/plain', $multipart, false],
        'application/octet-stream on a byte string' => [new Schema(types: [SchemaType::String], format: 'byte'), 'application/octet-stream', $multipart, false],
        'text/plain on a file part with no type' => [new Schema(isFilePart: true), 'text/plain', $form, true],
    ];
});

it('asks for an optional file part with sometimes, and a nullable one with present', function (): void {
    [$optional] = filePartRules(new Schema(types: [SchemaType::String], isFilePart: true), required: false);
    [$nullable] = filePartRules(new Schema(types: [SchemaType::String, SchemaType::Null], isFilePart: true));

    expect($optional['avatar'])->toBe(['sometimes', 'file'])
        ->and($nullable['avatar'])->toBe(['present', 'nullable', 'file']);
});

it('lets a PATCH leave a file part out', function (): void {
    [$rules] = filePartRules(new Schema(types: [SchemaType::String], isFilePart: true), method: 'patch');

    expect($rules['avatar'])->toBe(['sometimes', 'file']);
});

it('puts the file rules under part.* for several files', function (): void {
    [$rules] = filePartRules(new Schema(
        types: [SchemaType::Array],
        items: new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: 'image/png', maxLength: 2048),
        minItems: 1,
        maxItems: 5,
    ));

    expect($rules['avatar'])->toBe(['present', 'array', 'list', 'min:1', 'max:5'])
        ->and($rules['avatar.*'])->toBe(['file', 'mimetypes:image/png', 'max:2']);
});

// A file in JSON is a string, and the contract reaching it through both media
// types gets the string, because no rule serves a file and a string at once.
it('reads a file part as a string unless multipart is the only body', function (array $mediaTypes): void {
    [$rules, $findings] = filePartRules(new Schema(types: [SchemaType::String], isFilePart: true), mediaTypes: $mediaTypes);

    expect($rules['avatar'])->toBe(['present', 'string'])
        // `isFilePart` is no word of a contract: it is `format: binary` here, which is what the finding names.
        ->and($findings)->toContain('`avatar` states `format`')
        ->and($findings)->not->toContain('isFilePart');
})->with([
    'JSON' => [['application/json']],
    'a form' => [['application/x-www-form-urlencoded']],
    'multipart and JSON' => [['multipart/form-data', 'application/json']],
]);

it('says why a mixed body reads its file parts as strings', function (): void {
    [, $findings] = filePartRules(new Schema(types: [SchemaType::String], isFilePart: true), mediaTypes: ['multipart/form-data', 'application/json']);

    expect($findings)->toContain('A part the schema marks as a file is then read as a string');
});

it('does not read a file part that states another type as one', function (): void {
    [$rules] = filePartRules(new Schema(types: [SchemaType::Integer], isFilePart: true));

    expect($rules['avatar'])->toBe(['required', 'integer', 'numeric']);
});

it('keeps format: byte a string', function (): void {
    [$rules, $findings] = filePartRules(new Schema(types: [SchemaType::String], format: 'byte'));

    expect($rules['avatar'])->toBe(['present', 'string'])
        ->and($findings)->toContain('`format: byte`');
});

/*
 * `readOnly` on a request.
 *
 * OpenAPI 3.0: `required` on a `readOnly` property applies to responses only, so a
 * request that leaves it out is a valid one. 3.1 defers to JSON Schema, where `readOnly` is an
 * annotation, and the package reads a 3.1 document the same way.
 */

it('asks for no presence on a readOnly property the schema requires', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(
        [
            'id' => new Schema(types: [SchemaType::Integer], readOnly: true),
            'name' => new Schema(types: [SchemaType::String]),
        ],
        ['id', 'name'],
    )]), new RuleSetOptions);

    expect($set->rules)->toEqual([
        'id' => ['sometimes', new WholeNumber, 'numeric'],
        'name' => ['present', 'string'],
    ])->and(implode("\n", $set->findings))->toContain('`id` is `readOnly` and required')
        // 3.0 states it; 3.1 dropped the sentence, so a 3.1 document is read the same way, not by rule.
        ->and(implode("\n", $set->findings))->toContain('3.0 states it, and a 3.1 document is read the same way');
});

it('keeps the other rules of a readOnly property, and still reads its allOf', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(
        ['id' => new Schema(allOf: [new Schema(types: [SchemaType::String], minLength: 3, readOnly: true)])],
        ['id'],
    )]), new RuleSetOptions);

    expect($set->rules)->toBe(['id' => ['sometimes', 'string', 'min:3']]);
});

it('asks a nested object for no readOnly key', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(
        ['address' => new Schema(
            types: [SchemaType::Object],
            properties: [
                'id' => new Schema(types: [SchemaType::Integer], readOnly: true),
                'city' => new Schema(types: [SchemaType::String]),
            ],
            required: ['id', 'city'],
        )],
    )]), new RuleSetOptions);

    expect($set->rules['address'])->toBe(['sometimes', 'array', 'required_array_keys:city'])
        ->and(implode("\n", $set->findings))->toContain('`address.id` is `readOnly` and required');
});

it('does not make a readOnly property required through dependentRequired either', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'card' => new Schema(types: [SchemaType::String]),
            'id' => new Schema(types: [SchemaType::Integer], readOnly: true),
        ],
        dependentRequired: ['card' => ['id']],
    )]), new RuleSetOptions);

    expect($set->rules['id'])->toEqual(['sometimes', new WholeNumber, 'numeric']);
});

it('says nothing about a readOnly property that is not required', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(
        ['id' => new Schema(types: [SchemaType::Integer], readOnly: true)],
    )]), new RuleSetOptions);

    expect($set->rules)->toEqual(['id' => ['sometimes', new WholeNumber, 'numeric']])
        ->and($set->findings)->toBe([]);
});

// PHP rewrites a query name before Laravel sees it: `.` and a space become `_`, and `page[size]` becomes a
// nested array. The value is there, under the key PHP delivers, so the rule is keyed by that key (measured with
// `parse_str()`, which the request's query bag is built from) and the name the contract writes stays the label.
it('keys a query name PHP rewrites by the key PHP delivers', function (string $name, Schema $schema, array $rules, string $head, ?string $finding, array $unenforced = []): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [new QueryParameter($name, $schema, required: true)],
    ), new RuleSetOptions);

    // `toEqual`: a boolean's rule holds an `InRule`, which `toBe` compares by identity.
    expect($set->rules)->toEqual($rules)
        ->and(array_keys($set->rules))->toBe(array_keys($rules))
        ->and($set->queryKeys)->toBe([$head])
        ->and($set->unenforced)->toBe($unenforced);

    if ($finding === null) {
        expect($set->findings)->toBe([]);
    } else {
        expect(implode("\n", $set->findings))->toContain($finding);
    }
})->with([
    'a bracketed name' => ['page[size]', new Schema(types: [SchemaType::Integer]), ['page.size' => ['required', 'integer', 'numeric']], 'page', null],
    'three levels' => ['filter[created][gte]', new Schema(types: [SchemaType::Integer]), ['filter.created.gte' => ['required', 'integer', 'numeric']], 'filter', null],
    'a dot' => ['user.name', new Schema(types: [SchemaType::Integer]), ['user_name' => ['required', 'integer', 'numeric']], 'user_name', null],
    'a space' => ['a b', new Schema(types: [SchemaType::Integer]), ['a_b' => ['required', 'integer', 'numeric']], 'a_b', null],
    'a dot inside the brackets, which PHP keeps' => ['page[a.b]', new Schema(types: [SchemaType::Integer]), ['page.a\.b' => ['required', 'integer', 'numeric']], 'page', null],
    'a leading space, which PHP drops' => [' a', new Schema(types: [SchemaType::Integer]), ['a' => ['required', 'integer', 'numeric']], 'a', null],
    'an array, as presence only' => ['filter[ids]', new Schema(types: [SchemaType::Array]), ['filter.ids' => ['present']], 'filter', '`filter[ids]` is a `query` parameter typed `array`', ['type' => ['`filter[ids]`']]],
    // The finding hands over code to read the value, so it names the key PHP delivers (`filter.active`) and never the
    // contract's name, which finds nothing in the query bag.
    'a boolean, read under the delivered key' => ['filter[active]', new Schema(types: [SchemaType::Boolean]), ['filter.active' => ['required', new InRule(['true', 'false', '1', '0'])]], 'filter', '`\Illuminate\Support\Arr::has($request->query->all(), \'filter.active\') ? filter_var($request->validated(\'filter.active\'), FILTER_VALIDATE_BOOL) : null`'],
    // A step that holds a dot is no dotted key: `validated()` holds the value nested under it, so the read goes by steps.
    'a boolean, with a dot inside the brackets' => ['filter[a.b]', new Schema(types: [SchemaType::Boolean]), ['filter.a\\.b' => ['required', new InRule(['true', 'false', '1', '0'])]], 'filter', "`data_get(\$request->validated(), ['filter', 'a.b'])` holds the string as sent"],
    'an object, as sometimes' => ['filter[range]', new Schema(types: [SchemaType::Object]), ['filter.range' => ['sometimes']], 'filter', '`filter[range]` is a `query` parameter typed `object`', ['required' => ['`filter[range]`'], 'type' => ['`filter[range]`']]],
]);

// A query bag holds `page => [size => ...]`, so `validationData()` reads the key `page` once, however many names
// are delivered below it.
it('reads each query key once however many rewritten names share it', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [
            new QueryParameter('page[size]', new Schema(types: [SchemaType::Integer])),
            new QueryParameter('page[number]', new Schema(types: [SchemaType::Integer])),
            new QueryParameter('limit', new Schema(types: [SchemaType::Integer])),
        ],
    ), new RuleSetOptions);

    expect($set->queryKeys)->toBe(['page', 'limit'])
        ->and($set->rules)->toBe([
            'page.size' => ['sometimes', 'integer', 'numeric'],
            'page.number' => ['sometimes', 'integer', 'numeric'],
            'limit' => ['sometimes', 'integer', 'numeric'],
        ]);
});

// Two names on separate paths are two keys, however much of the text they share: `filter[a]` is no prefix of
// `filter[ab][c]`.
it('keeps the rule of rewritten query names that are not on one path', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [
            new QueryParameter('filter[a]', new Schema(types: [SchemaType::Integer])),
            new QueryParameter('filter[ab][c]', new Schema(types: [SchemaType::Integer])),
        ],
    ), new RuleSetOptions);

    expect($set->rules)->toBe(['filter.a' => ['sometimes', 'integer', 'numeric'], 'filter.ab.c' => ['sometimes', 'integer', 'numeric']])
        ->and($set->queryKeys)->toBe(['filter'])
        ->and($set->findings)->toBe([]);
});

// PHP gives a name that appends (`ids[]`, each value at the next free index) or that it delivers nowhere (`[x]`) no
// key a rule can hold, and a `*` is Laravel's wildcard in a rule key. Each keeps a finding and no rule, and the doctor
// still sees what the contract asks of it.
it('keeps reporting a query name PHP appends to or delivers under no name', function (string $name, string $reason): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [
            new QueryParameter($name, new Schema(types: [SchemaType::Integer]), required: true),
            new QueryParameter('limit', new Schema(types: [SchemaType::Integer])),
        ],
    ), new RuleSetOptions);

    expect($set->rules)->toBe(['limit' => ['sometimes', 'integer', 'numeric']])
        ->and($set->queryKeys)->toBe(['limit'])
        ->and($set->unenforced)->toBe(['required' => ['`'.$name.'`'], 'type' => ['`'.$name.'`']])
        ->and(implode("\n", $set->findings))->toContain('`'.$name.'`')
        ->and(implode("\n", $set->findings))->toContain($reason);
})->with([
    'a list' => ['ids[]', 'whose name PHP appends to'],
    'a list of objects' => ['a[][b]', 'whose name PHP appends to'],
    'a list with a tail' => ['a[]b', 'whose name PHP appends to'],
    'no name' => ['[x]', 'whose name PHP delivers under no name'],
    'a wildcard below a key' => ['page[*]', 'carries a `*`'],
]);

// The `*` is checked first: a name that PHP also rewrites would get the wildcard key `page.*` otherwise.
it('keeps a star in a bracketed query name out of the rule keys', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [new QueryParameter('page[*]', new Schema(types: [SchemaType::Integer]), required: true)],
    ), new RuleSetOptions);

    expect($set->rules)->toBe([])
        ->and(implode("\n", $set->findings))->not->toContain('page.*');
});

// One key holds the body's value and the query's, so a rule for the query's would judge the body's. No rule is
// emitted for it, so the build is not choosing which half of the contract to enforce, and the body's own rules are
// what they were: this is a finding, not the refusal a plain name gets.
it('keeps reporting a query name delivered under a key the body arrives under', function (array $content, string $name, string $key): void {
    $query = new QueryParameter($name, new Schema(types: [SchemaType::Integer]), required: true);
    $alone = RuleSetBuilder::for(operationWithInput(content: $content), new RuleSetOptions);
    $set = RuleSetBuilder::for(operationWithInput(content: $content, query: [$query]), new RuleSetOptions);

    expect($set->rules)->toEqual($alone->rules)
        ->and($set->queryKeys)->toBe([])
        ->and($set->unenforced)->toBe(['required' => ['`'.$name.'`'], 'type' => ['`'.$name.'`']])
        ->and(implode("\n", $set->findings))->toContain('`'.$name.'` is a `query` parameter that PHP delivers under `'.$key.'`, a key the body arrives under too');
})->with([
    'a JSON body property' => [['application/json' => objectSchema(['page' => new Schema(types: [SchemaType::Integer])])], 'page[size]', 'page'],
    'a form body bracketed name' => [['application/x-www-form-urlencoded' => objectSchema(['page[number]' => new Schema(types: [SchemaType::Integer])])], 'page[size]', 'page'],
    'a JSON body name a query dot becomes' => [['application/json' => objectSchema(['user_name' => new Schema(types: [SchemaType::String])])], 'user.name', 'user_name'],
]);

// PHP gives two names one value when they arrive under the same key (`user.name` and `user_name`), or when one is
// an index of a list the other appends to (`ids[1]` and `ids[]`): the value of one is the value of the other, so a rule
// for either would judge both. Neither gets a rule, and each pair is told once.
it('gives no rule to a rewritten query name that overlaps another query name', function (array $names, string $marker, string $finding): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: array_values(array_map(
            static fn (string $name): QueryParameter => new QueryParameter($name, new Schema(types: [SchemaType::Integer]), required: true),
            $names,
        )),
    ), new RuleSetOptions);
    $lost = array_map(
        static fn (string $name): string => '`'.$name.'`',
        $names,
    );

    expect($set->rules)->toBe([])
        ->and($set->whenNotArray)->toBe([])
        ->and($set->queryKeys)->toBe([])
        ->and($set->unenforced['required'])->toBe($lost)
        ->and(implode("\n", $set->findings))->toContain($finding)
        ->and(substr_count(implode("\n", $set->findings), $marker))->toBe(1);
})->with([
    'a rewritten name and the plain name it becomes' => [['user_name', 'user.name'], 'under one key', '`user_name` and `user.name` are `query` parameters PHP delivers under one key (`user_name`)'],
    'two rewritten names under one key' => [['a.b', 'a b'], 'under one key', '`a.b` and `a b` are `query` parameters PHP delivers under one key (`a_b`)'],
    'an index and a list PHP appends at any index of' => [['ids[1]', 'ids[]'], 'at any index', '`ids[1]` and `ids[]` are `query` parameters whose keys overlap: PHP appends `ids[]` at any index of `ids`'],
]);

// What the exact-key pairs above leave out: the name beside a pair is untouched, and two names that share a head but
// no path are no pair: `filter[a]` is no prefix of `filter[ab][c]`, so both keep their rules and `filter` is read.
it('gives no rule to either of two query names PHP delivers under one key', function (array $names, array $rules, array $queryKeys, array $lost): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: array_values(array_map(
            static fn (string $name): QueryParameter => new QueryParameter($name, new Schema(types: [SchemaType::Integer]), required: true),
            [...$names, 'limit'],
        )),
    ), new RuleSetOptions);

    expect($set->rules)->toBe(array_fill_keys([...$rules, 'limit'], ['required', 'integer', 'numeric']))
        ->and($set->whenNotArray)->toBe([])
        ->and($set->queryKeys)->toBe($queryKeys)
        ->and($set->unenforced['required'] ?? [])->toBe($lost);
})->with([
    'a third name beside a pair' => [['user_name', 'user.name'], [], ['limit'], ['`user_name`', '`user.name`']],
    'two names on different paths of one head' => [['filter[a]', 'filter[ab][c]'], ['filter.a', 'filter.ab.c'], ['filter', 'limit'], []],
]);

// A name beside the names PHP nests under it (`page` beside `page[size]`, `ids` beside `ids[]`) keeps its rules. PHP
// builds `page => [size => 3]` for the nested one, so the rules judge it only when its value is not an array, and the
// plain name stays in `QUERY_KEYS`, so `validated('page')` carries `?page=2` as it did before.
it('keeps a plain query name behind a shape check beside the names PHP nests under it', function (array $names, array $rules, array $shaped, array $lost, array $queryKeys): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: array_values(array_map(
            static fn (string $name): QueryParameter => new QueryParameter($name, new Schema(types: [SchemaType::Integer], minimum: 1.0), required: true),
            $names,
        )),
    ), new RuleSetOptions);

    expect(array_keys($set->rules))->toBe($rules)
        ->and($set->whenNotArray)->toBe($shaped)
        ->and($set->queryKeys)->toBe($queryKeys)
        ->and($set->unenforced['required'] ?? [])->toBe($lost)
        ->and(implode("\n", $set->findings))->not->toContain('under one key')
        ->and(implode("\n", $set->findings))->not->toContain('keys overlap');
})->with([
    'a plain name and a bracketed one below it' => [['page', 'page[size]'], ['page', 'page.size'], ['page' => ['page']], [], ['page']],
    'a plain name and a list it is appended to' => [['ids', 'ids[]'], ['ids'], ['ids' => ['ids']], ['`ids[]`'], ['ids']],
    'a plain name and a wildcard below it' => [['page', 'page[*]'], ['page'], ['page' => ['page']], ['`page[*]`'], ['page']],
    'a plain name and a rewritten one below it' => [['user_name', 'user_name[x]'], ['user_name', 'user_name.x'], ['user_name' => ['user_name']], [], ['user_name']],
    'a bracketed name below another bracketed name' => [['filter[a]', 'filter[a][b]'], ['filter.a', 'filter.a.b'], ['filter.a' => ['filter', 'a']], [], ['filter']],
    'a chain of three' => [['filter', 'filter[a]', 'filter[a][b]'], ['filter', 'filter.a', 'filter.a.b'], ['filter' => ['filter'], 'filter.a' => ['filter', 'a']], [], ['filter']],
]);

// What the array branch of the shape check does with the array PHP built. Laravel keeps an `array` key's unchecked
// content out of `validated()` only when a rule sits below it, so a name with a rule below keeps `array`, and one with
// none below (`ids[]` is appended, `page[*]` has a `*`) drops the array with `exclude`.
it('drops the array beside a plain query name only when no name below it has a rule', function (array $names, array $dropped): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: array_values(array_map(
            static fn (string $name): QueryParameter => new QueryParameter($name, new Schema(types: [SchemaType::Integer])),
            $names,
        )),
    ), new RuleSetOptions);

    expect($set->dropsArray)->toBe($dropped);
})->with([
    'a rule below' => [['page', 'page[size]'], []],
    'a list it is appended to' => [['ids', 'ids[]'], ['ids']],
    'a wildcard below it' => [['page', 'page[*]'], ['page']],
    // `ids[x]` sits at an index the list can append at, so it has no rule either.
    'a list and a name at one of its indexes' => [['ids', 'ids[]', 'ids[x]'], ['ids']],
    'a rule below and a wildcard' => [['page', 'page[*]', 'page[size]'], []],
    'a chain whose last name has a rule' => [['filter', 'filter[a]', 'filter[a][b]'], []],
    'a name PHP delivers under no name beside it' => [['page', '[x]'], []],
]);

// An array or an object parameter's rules do not judge the shape of the value, so there is nothing to skip.
it('leaves a query name typed array without a shape check', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [
            new QueryParameter('filter[ids]', new Schema(types: [SchemaType::Array]), required: true),
            new QueryParameter('filter[ids][0]', new Schema(types: [SchemaType::Integer]), required: true),
        ],
    ), new RuleSetOptions);

    expect($set->rules)->toBe(['filter.ids' => ['present'], 'filter.ids.0' => ['required', 'integer', 'numeric']])
        ->and($set->whenNotArray)->toBe([]);
});

// A plain name beside a body key is refused, and that comes before the overlap: a contract that is refused today stays
// refused, whatever else the plain name overlaps.
it('refuses a plain query name beside a body key before it gives the name no rule', function (): void {
    $build = fn () => RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['page' => new Schema(types: [SchemaType::String])])],
        query: [
            new QueryParameter('page', new Schema(types: [SchemaType::Integer])),
            new QueryParameter('page[size]', new Schema(types: [SchemaType::Integer])),
        ],
    ), new RuleSetOptions);

    expect($build)->toThrow(ConflictingInputException::class, 'both as a property of its request body');
});

// Laravel's `mimetypes` reads the type libmagic sniffs from the content, and a
// real CSV, Markdown or YAML file sniffs as `text/plain` (an XML file as
// `text/xml`), so a rule for the type the contract names refuses every real file.
it('emits no mimetypes for a type the content cannot be sniffed as', function (string $declared): void {
    [$rules, $findings] = filePartRules(new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: $declared));

    expect($rules['avatar'])->toBe(['required', 'file'])
        ->and($findings)->toContain('`avatar` declares `contentMediaType: '.strtolower(explode(';', $declared)[0]).'`')
        ->and($findings)->toContain('sniffs');
})->with([
    'text/csv',
    'text/markdown',
    'Text/CSV; charset=utf-8',
    'application/json',
    'application/xml',
    'application/ld+json',
    'application/yaml',
    'application/x-yaml',
]);

it('keeps mimetypes for a binary type the content is sniffed as', function (string $declared): void {
    [$rules] = filePartRules(new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: $declared));

    expect($rules['avatar'])->toBe(['required', 'file', 'mimetypes:'.$declared]);
    // A wildcard is matched on the type's first half, which a text file's sniffed type has: `text/*` holds for a real CSV.
})->with(['image/png', 'application/pdf', 'application/zip', 'image/svg+xml', 'text/*']);

// JSON Schema applies `properties` to objects only, and a body that names properties
// is an object whether or not it says `type: object`: generators that omit the type
// are common. Read as a bare value, it got no rule at all.
it('reads a body that names properties and no type as an object', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => new Schema(
        properties: ['name' => new Schema(types: [SchemaType::String])],
        required: ['name'],
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect($set->rules)->toBe(['name' => ['present', 'string']])
        ->and($set->closedKeys)->toBe(['name'])
        ->and(implode('', $set->findings))->not->toContain('not an object');
});

// The one place a request is stricter than the contract on purpose: the schema accepts the JSON
// string `"Ada"` there, and a rule set cannot say "an object, or anything else" at the root.
it('says a body with properties and no type refuses a body that is not an object', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => new Schema(
        properties: ['name' => new Schema(types: [SchemaType::String])],
    )]), new RuleSetOptions);

    expect(implode("\n", $set->findings))->toContain('names `properties` and no `type`, so it is read as an object')
        ->and(implode("\n", $set->findings))->toContain('stricter than the contract');
});

// A form cannot send a root that is not an object, so the finding is true of a JSON body only.
it('says nothing about a non-object root of a body with properties and no type that is only a form', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        properties: ['name' => new Schema(types: [SchemaType::String])],
    )]), new RuleSetOptions);

    expect(implode("\n", $set->findings))->not->toContain('no `type`')
        ->and($set->jsonRoot)->toBeFalse();
});

it('has the request check the root of an object body read as JSON', function (): void {
    $typed = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(
        ['name' => new Schema(types: [SchemaType::String])],
    )]), new RuleSetOptions);
    $both = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => objectSchema(['name' => new Schema(types: [SchemaType::String])]),
        'multipart/form-data' => objectSchema(['name' => new Schema(types: [SchemaType::String])]),
    ]), new RuleSetOptions);

    expect($typed->jsonRoot)->toBeTrue()
        ->and($typed->nullableRoot)->toBeFalse()
        ->and($both->jsonRoot)->toBeTrue();
});

it('says nothing of the kind when the body states type: object', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(
        ['name' => new Schema(types: [SchemaType::String])],
    )]), new RuleSetOptions);

    expect(implode("\n", $set->findings))->not->toContain('no `type`');
});

it('still reports a body that states no type and no properties', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => new Schema(required: ['name'])]), new RuleSetOptions);

    expect($set->rules)->toBe([])
        ->and(implode('', $set->findings))->toContain('is not an object');
});

// The sentence explains why a file part is a string, so it is written only when the
// schema has one. Under a body with none it described something that was not there.
it('does not explain a file part the mixed body does not have', function (): void {
    [, $findings] = filePartRules(new Schema(types: [SchemaType::String]), mediaTypes: ['multipart/form-data', 'application/json']);

    expect($findings)->toContain('over one schema')
        ->and($findings)->not->toContain('A part the schema marks as a file');
});

// The sentence is a gap, so the doctor reports it too: it names the keyword the contract wrote for the file, and the
// part it is on, whatever the second media type is.
it('reports the part a mixed body reads as a string, on the keyword the contract wrote for the file', function (Schema $schema, array $mediaTypes, array $unenforced): void {
    $set = RuleSetBuilder::for(operationWithInput(content: array_fill_keys($mediaTypes, $schema)), new RuleSetOptions);
    $named = array_values(array_filter($set->findings, static fn (string $line): bool => str_contains($line, 'A part the schema marks as a file')));

    // The sentence stays first, ahead of the sentences of the fields it explains.
    expect($named)->toHaveCount(1)
        ->and($set->findings[0])->toBe($named[0])
        ->and($set->unenforced)->toBe($unenforced)
        ->and($set->leavesUnenforced())->toBeTrue();
})->with(function (): array {
    $binary = new Schema(types: [SchemaType::String], isFilePart: true);
    $png = new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: 'image/png');
    $json = ['multipart/form-data', 'application/json'];

    return [
        'binary beside JSON' => [objectSchema(['avatar' => $binary]), $json, ['format' => ['`avatar`']]],
        'binary beside a form' => [objectSchema(['avatar' => $binary]), ['multipart/form-data', 'application/x-www-form-urlencoded'], ['format' => ['`avatar`']]],
        'a media type beside JSON' => [objectSchema(['avatar' => $png]), $json, ['contentMediaType' => ['`avatar`']]],
        'binary in an array' => [objectSchema(['docs' => new Schema(types: [SchemaType::Array], items: $binary)]), $json, ['format' => ['`docs`[]']]],
        'binary in a nested object' => [objectSchema(['meta' => objectSchema(['doc' => $binary])]), $json, ['format' => ['`meta.doc`']]],
    ];
});

it('explains a file part that sits inside a nested object, an array or an allOf', function (Schema $schema): void {
    $set = RuleSetBuilder::for(operationWithInput(content: [
        'multipart/form-data' => $schema,
        'application/json' => $schema,
    ]), new RuleSetOptions);

    expect(implode("\n", $set->findings))->toContain('A part the schema marks as a file');
})->with([
    'a nested object' => [objectSchema(['meta' => objectSchema(['doc' => new Schema(types: [SchemaType::String], isFilePart: true)])])],
    'an array' => [objectSchema(['docs' => new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::String], isFilePart: true))])],
    'an allOf' => [new Schema(allOf: [objectSchema(['doc' => new Schema(types: [SchemaType::String], isFilePart: true)])])],
]);

/*
 * A boolean the way a form writes one. OpenAPI's default `form` style serializes
 * `true` as the text `true`, which Laravel's `boolean` refuses, so a query
 * parameter and a form-encoded or multipart field accept the four spellings.
 */

it('reads a boolean query parameter as the spellings a query string can carry', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [new QueryParameter('notify', new Schema(types: [SchemaType::Boolean]), required: true)],
    ), new RuleSetOptions);

    expect($set->rules)->toEqual(['notify' => ['required', new InRule(['true', 'false', '1', '0'])]])
        ->and(implode("\n", $set->findings))->toContain('`notify` is a boolean read from a query string')
        ->and(implode("\n", $set->findings))->toContain("`validated('notify')` holds the string as sent")
        // The contract writes `true` and `false`: the finding owns up to the two more, and to the
        // read that works, since `"false"` is a truthy string.
        ->and(implode("\n", $set->findings))->toContain('`"1"` and `"0"` are accepted too')
        // `filter_var(null, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)` is `false`, so an absent
        // parameter would read as `false`: the suggested read asks `has()` first.
        ->and(implode("\n", $set->findings))->toContain('`$request->query->has(\'notify\') ? filter_var($request->validated(\'notify\'), FILTER_VALIDATE_BOOL) : null`')
        ->and(implode("\n", $set->findings))->toContain('`null` when it was not sent');
});

it('reads a boolean field of a form or multipart body the same way', function (string $mediaType): void {
    $set = RuleSetBuilder::for(operationWithInput(content: [$mediaType => objectSchema(
        ['active' => new Schema(types: [SchemaType::Boolean, SchemaType::Null])],
    )]), new RuleSetOptions);

    expect($set->rules['active'])->toEqual(['sometimes', 'nullable', new InRule(['true', 'false', '1', '0'])])
        ->and(implode("\n", $set->findings))->toContain('`active` is a boolean read from a form body')
        ->and(implode("\n", $set->findings))->toContain('`"1"` and `"0"` are accepted too');
})->with(['application/x-www-form-urlencoded', 'multipart/form-data']);

it('reads a boolean of a JSON body as a boolean and nothing looser', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(
        ['active' => new Schema(types: [SchemaType::Boolean])],
    )]), new RuleSetOptions);

    expect($set->rules['active'])->toBe(['sometimes', 'boolean:strict'])
        ->and($set->findings)->toBe([]);
});

// One rule set cannot read the text a form carries and still refuse a string in JSON, so a body that is both lets a
// JSON client's text through, and the file says per field what it gets through. A number and a boolean keep the loose
// rule; an integer judges a JSON number by its value and only accepts the text. These are prose findings, not "stricter
// than the contract": they are gaps, so they count in the build warning, and the doctor names the field's type.
it('says what a body that is JSON and a form lets through', function (SchemaType $type, array $rules, string $finding, string $mediaType): void {
    $schema = objectSchema(['field' => new Schema(types: [$type])]);
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $schema, $mediaType => $schema]), new RuleSetOptions);

    $named = array_values(array_filter($set->findings, static fn (string $text): bool => str_starts_with($text, '`field` is a')));

    expect($set->rules['field'])->toEqual(['sometimes', ...$rules])
        ->and($named)->toBe([$finding])
        ->and($set->stricter)->toBe([])
        ->and($set->unenforced)->toBe(['type' => ['`field`']]);
})->with([
    'an integer' => [
        SchemaType::Integer,
        [new WholeNumber(acceptsText: true), 'numeric'],
        '`field` is an integer in a body that is JSON and also a form. One rule set cannot read the text a form carries and '
            .'still refuse a string in JSON, so it accepts an integer written as text: a JSON client\'s `"42"` gets through, '
            .'though the contract refuses it.',
    ],
    'a number' => [
        SchemaType::Number,
        ['numeric'],
        '`field` is a number in a body that is JSON and also a form. One rule set cannot read the text a form carries and '
            .'still refuse a string in JSON, so it keeps `numeric`: a JSON client\'s `"1.5"` gets through, though the '
            .'contract refuses it.',
    ],
    'a boolean' => [
        SchemaType::Boolean,
        ['boolean'],
        '`field` is a boolean in a body that is JSON and also a form. One rule set cannot read the text a form carries and '
            .'still refuse a string in JSON, so it keeps `boolean`: a JSON client\'s `"1"` and `1` get through, though the '
            .'contract refuses them, and a form\'s `"true"` is refused, though the contract accepts it.',
    ],
])->with(['application/x-www-form-urlencoded', 'multipart/form-data']);

it('reads the booleans of an enumeration as every spelling of them', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'get',
        query: [new QueryParameter('on', new Schema(types: [SchemaType::Boolean], enum: [true]))],
    ), new RuleSetOptions);

    expect($set->rules['on'])->toEqual(['sometimes', new InRule(['true', '1'])]);
});

// The one place a `mimetypes` rule is stricter than the contract: Laravel turns away a
// file named like PHP whatever its type, and no rule turns that off. The principle allows
// it when matching the contract would be far too complex, and the file says so.
it('says that mimetypes refuses a file named like PHP, and only when it emits mimetypes', function (): void {
    [, $typed] = filePartRules(new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: 'image/png'));
    [, $untyped] = filePartRules(new Schema(types: [SchemaType::String], isFilePart: true));

    expect($typed)->toContain('A `mimetypes` rule in this request is stricter than the contract in one case')
        ->and($typed)->toContain('PHP extension')
        ->and($untyped)->not->toContain('stricter than the contract');
});

it('says it once for a request with several typed file parts', function (): void {
    $png = new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: 'image/png');
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => objectSchema(['a' => $png, 'b' => $png])]), new RuleSetOptions);

    expect(substr_count(implode("\n", $set->findings), 'stricter than the contract'))->toBe(1);
});

/*
 * PHP renames a name before Laravel sees a form-encoded or multipart body, the way it does a
 * query string (measured with a real PHP SAPI, `curl -d` and `curl -F`: `user.name` arrives as
 * `user_name`, `a b` as `a_b`, `page[size]` as `page => [size => ...]`), and only the top-level
 * name: `address[a.b]` keeps its dot. A JSON body keeps every name as written.
 */

it('keys the rules of a top-level body name PHP rewrites by the name a form delivers', function (string $mediaType): void {
    $set = RuleSetBuilder::for(operationWithInput(content: [$mediaType => objectSchema(
        [
            'user.name' => new Schema(types: [SchemaType::String]),
            'a b' => new Schema(types: [SchemaType::String]),
            'page[size]' => new Schema(types: [SchemaType::Integer]),
            'plain' => new Schema(types: [SchemaType::String]),
            'address' => objectSchema(['a.b' => new Schema(types: [SchemaType::String])]),
        ],
        ['user.name', 'a b', 'plain'],
    )]), new RuleSetOptions);

    expect($set->rules)->toBe([
        'user_name' => ['present', 'string'],
        'a_b' => ['present', 'string'],
        'page.size' => ['sometimes', 'integer', 'numeric'],
        'plain' => ['present', 'string'],
        'address' => ['sometimes', 'array'],
        'address.a\.b' => ['sometimes', 'string'],
    ])
        // What `dto()` reads the value from, by the name the contract writes.
        ->and($set->formPaths)->toBe(['user.name' => ['user_name'], 'a b' => ['a_b'], 'page[size]' => ['page', 'size']])
        ->and($set->uncheckedNames)->toBe([])
        ->and(implode("\n", $set->findings))->not->toContain('rewrites');
})->with(['application/x-www-form-urlencoded', 'multipart/form-data']);

it('escapes a dot a delivered path keeps below the top level', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => objectSchema(
        ['address[a.b]' => new Schema(types: [SchemaType::String])],
    )]), new RuleSetOptions);

    expect($set->rules)->toBe(['address.a\.b' => ['sometimes', 'string']])
        ->and($set->formPaths)->toBe(['address[a.b]' => ['address', 'a.b']]);
});

it('keeps the rule for a dotted name in a JSON body', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema(
        ['user.name' => new Schema(types: [SchemaType::String])],
        ['user.name'],
    )]), new RuleSetOptions);

    expect($set->rules)->toBe(['user\.name' => ['present', 'string']])
        ->and($set->formPaths)->toBe([])
        ->and($set->uncheckedNames)->toBe([]);
});

// One rule set serves both, and no key finds both names: the JSON name keeps its type, and what a
// form client sends is not checked. A presence rule would refuse every form client, which is
// stricter than the contract, so a required name is not asked for.
it('keeps the type of the JSON name when the body is also a form, and says where a form value arrives', function (): void {
    $schema = objectSchema(['user.name' => new Schema(types: [SchemaType::String])], ['user.name']);
    $set = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $schema,
        'application/x-www-form-urlencoded' => $schema,
    ]), new RuleSetOptions);

    expect($set->rules)->toBe(['user\.name' => ['sometimes', 'string']])
        ->and($set->formPaths)->toBe([])
        ->and(array_keys($set->uncheckedNames))->toBe(['user.name'])
        ->and(implode("\n", $set->findings))
        ->toContain('`user.name` is a property of a body that is JSON and a form at once')
        ->toContain('A form client sends it as `user.name`, which PHP delivers as `user_name`')
        ->toContain('not checked there')
        // The JSON client loses it too: one rule set serves both, and `rules()` does not branch on the media type.
        ->toContain('not asked for from a JSON client either')
        ->toContain('a JSON body that leaves it out is accepted, which the contract refuses');
});

it('names a delivered path in the finding of a mixed body', function (): void {
    $schema = objectSchema(['page[size]' => new Schema(types: [SchemaType::Integer])]);
    $set = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $schema,
        'multipart/form-data' => $schema,
    ]), new RuleSetOptions);

    expect(implode("\n", $set->findings))->toContain('A form client sends it as `page[size]`, which PHP delivers as `page.size`')
        ->and($set->rules)->toEqual(['page[size]' => ['sometimes', new WholeNumber(acceptsText: true), 'numeric']]);
});

// Two contract names PHP delivers as one key, or a declared name equal to the delivered one, cannot
// be told apart in the data: no rule for any of them, one finding naming both.
it('gives no rule to names PHP delivers as one key, and names both', function (array $names): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => objectSchema(
        [...array_fill_keys($names, new Schema(types: [SchemaType::String])), 'plain' => new Schema(types: [SchemaType::String])],
        array_values($names),
    )]), new RuleSetOptions);

    expect($set->rules)->toBe(['plain' => ['sometimes', 'string']])
        ->and(array_keys($set->uncheckedNames))->toBe($names)
        ->and($set->formPaths)->toBe([])
        ->and(implode("\n", $set->findings))
        ->toContain('`'.$names[0].'` and `'.$names[1].'` reach Laravel under one name, `');
})->with([
    'two rewritten names' => [['a b', 'a.b']],
    'a rewritten and a plain name' => [['user.name', 'user_name']],
]);

// A name delivered below a top-level key another name uses: `page[size]` is `page => [size => ...]`. The upper name keeps
// its rules behind a shape check, as a `query` name does, and the nested one keeps its own under the key PHP delivers.
it('keeps a bracketed name delivered below a declared top-level name, and the name above it', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => objectSchema(
        ['page' => new Schema(types: [SchemaType::String]), 'page[size]' => new Schema(types: [SchemaType::Integer]), 'plain' => new Schema(types: [SchemaType::String])],
        ['plain'],
    )]), new RuleSetOptions);

    expect($set->rules)->toBe(['page' => ['sometimes', 'string'], 'page.size' => ['sometimes', 'integer', 'numeric'], 'plain' => ['present', 'string']])
        ->and($set->whenNotArray)->toBe(['page' => ['page']])
        ->and($set->uncheckedNames)->toBe([])
        // Nothing is left unenforced, so `spec:build` has nothing to warn about.
        ->and($set->leavesUnenforced())->toBeFalse()
        ->and(implode("\n", $set->findings))->not->toContain('is delivered by a form as');
});

// What a form body does with a name beside the names PHP nests under it (`page` beside `page[size]`): `page` keeps its
// rules behind `Rule::when()`, judged only when its value is not an array, and `page[size]` keeps its own, keyed by the
// path PHP delivers it under and read back by `dto()`. At any depth, and in a chain. `ids[]` is read as `ids.0`, since
// a form has no append notion, and `page[*]` has a `*`, which keeps its finding and no rule, and claims its path only
// to shape the name above it. `filter[a]` is no prefix of `filter[ab][c]`, so that pair has no shape check.
it('keeps a plain form name behind a shape check beside the names a form nests under it', function (string $mediaType, array $names, array $rules, array $shaped, array $formPaths): void {
    $set = RuleSetBuilder::for(operationWithInput(content: [$mediaType => objectSchema(
        array_map(static fn (): Schema => new Schema(types: [SchemaType::Integer], minimum: 1.0), array_flip($names)),
    )]), new RuleSetOptions);

    expect(array_keys($set->rules))->toBe($rules)
        ->and($set->whenNotArray)->toBe($shaped)
        ->and($set->formPaths)->toBe($formPaths)
        ->and($set->arrayKeys)->toBe([])
        ->and($set->uncheckedNames)->toBe([])
        ->and(implode("\n", $set->findings))->not->toContain('tell their values')
        ->and(implode("\n", $set->findings))->not->toContain('is delivered by a form as');
})->with(['application/x-www-form-urlencoded', 'multipart/form-data'])->with([
    'a plain name and a bracketed one below it' => [['page', 'page[size]'], ['page', 'page.size'], ['page' => ['page']], ['page[size]' => ['page', 'size']]],
    'a bracketed name below another bracketed name' => [['filter[a]', 'filter[a][b]'], ['filter.a', 'filter.a.b'], ['filter.a' => ['filter', 'a']], ['filter[a]' => ['filter', 'a'], 'filter[a][b]' => ['filter', 'a', 'b']]],
    'a chain of three' => [
        ['filter', 'filter[a]', 'filter[a][b]'],
        ['filter', 'filter.a', 'filter.a.b'],
        ['filter' => ['filter'], 'filter.a' => ['filter', 'a']],
        ['filter[a]' => ['filter', 'a'], 'filter[a][b]' => ['filter', 'a', 'b']],
    ],
    'a plain name and a list it is appended to' => [['ids', 'ids[]'], ['ids', 'ids.0'], ['ids' => ['ids']], ['ids[]' => ['ids', '0']]],
    'a plain name and a rewritten one below it' => [['user_name', 'user_name[x]'], ['user_name', 'user_name.x'], ['user_name' => ['user_name']], ['user_name[x]' => ['user_name', 'x']]],
    'an optional plain name and a wildcard below it' => [['page', 'page[*]'], ['page'], ['page' => ['page']], []],
    'two names on different paths of one head' => [['filter[a]', 'filter[ab][c]'], ['filter.a', 'filter.ab.c'], [], ['filter[a]' => ['filter', 'a'], 'filter[ab][c]' => ['filter', 'ab', 'c']]],
]);

// The array branch, as on the query side: `array` when a name below the plain one has a rule, `exclude` when none has
// (`page[*]` has a `*`, and the pair `a.b[c]` and `a_b[c]` share a key, so `a_b` has no ruled name below it).
it('drops the array beside a plain form name only when no name below it has a rule', function (array $names, array $dropped): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => objectSchema(
        array_map(static fn (): Schema => new Schema(types: [SchemaType::Integer]), array_flip($names)),
    )]), new RuleSetOptions);

    expect($set->dropsArray)->toBe($dropped);
})->with([
    'a rule below' => [['page', 'page[size]'], []],
    'a wildcard below it' => [['page', 'page[*]'], ['page']],
    'a wildcard and a rule below it' => [['page', 'page[*]', 'page[size]'], []],
    'a list it is appended to' => [['ids', 'ids[]'], []],
    'a chain whose last name has a rule' => [['filter', 'filter[a]', 'filter[a][b]'], []],
    'a pair below it, which has no rule' => [['a_b', 'a.b[c]', 'a_b[c]'], ['a_b']],
]);

// A body that is JSON and a form judges a plain name by its own rule beside a `*` name: a JSON client's `{"page": [1]}`
// is refused by it, as the contract refuses it. And a `*` name of a form body claims its path only against the names
// of that body, so a `query` parameter of the same name still builds.
it('does not let a wildcard name shape a plain name outside a body read only as a form', function (): void {
    $schema = objectSchema([
        'page' => new Schema(types: [SchemaType::Integer]),
        'page[*]' => new Schema(types: [SchemaType::Integer]),
    ]);
    $mixed = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $schema,
        'multipart/form-data' => $schema,
    ]), new RuleSetOptions);
    $beside = RuleSetBuilder::for(operationWithInput(
        content: ['multipart/form-data' => objectSchema(['page[*]' => new Schema(types: [SchemaType::Integer])])],
        query: [new QueryParameter('page', new Schema(types: [SchemaType::Integer]))],
    ), new RuleSetOptions);

    expect($mixed->rules)->toEqual(['page' => ['sometimes', new WholeNumber(acceptsText: true), 'numeric']])
        ->and($mixed->whenNotArray)->toBe([])
        ->and($mixed->formPaths)->toBe([])
        ->and($beside->rules)->toBe(['page' => ['sometimes', 'integer', 'numeric']])
        ->and($beside->whenNotArray)->toBe([]);
});

// A `page` the contract asks for keeps today's rule beside a `*` name: shaping it would let `page[*]=5` alone satisfy it,
// a 422 turned into a 200. What the rule still refuses, `page=2&page[*]=5` (PHP keeps the later name, so `page` arrives
// as an array), is stricter than the contract, and the file says so.
it('keeps the rule of a plain form name whose presence is asked for beside a wildcard name, and says it is stricter', function (Schema $schema, array $rules): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => $schema]), new RuleSetOptions);

    expect($set->rules)->toBe($rules)
        ->and($set->whenNotArray)->toBe([])
        ->and($set->dropsArray)->toBe([])
        ->and($set->stricter)->toHaveCount(1)
        ->and($set->stricter[0])->toContain('`page`')->toContain('`page[*]`')->toContain('page=2&page[*]=5')
        ->and($set->findings)->toContain($set->stricter[0]);
})->with([
    'a required name' => [
        objectSchema(['page' => new Schema(types: [SchemaType::Integer]), 'page[*]' => new Schema(types: [SchemaType::Integer])], ['page']),
        ['page' => ['required', 'integer', 'numeric']],
    ],
    'a dependent name' => [
        new Schema(
            types: [SchemaType::Object],
            properties: ['page' => new Schema(types: [SchemaType::Integer]), 'other' => new Schema(types: [SchemaType::String]), 'page[*]' => new Schema(types: [SchemaType::Integer])],
            dependentRequired: ['other' => ['page']],
        ),
        ['page' => ['present_with:other', 'integer', 'numeric'], 'other' => ['sometimes', 'string']],
    ],
]);

it('keeps the rule of a required plain form name beside a wildcard name in a body that may be absent', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['multipart/form-data' => objectSchema(
            ['page' => new Schema(types: [SchemaType::Integer]), 'other' => new Schema(types: [SchemaType::String]), 'page[*]' => new Schema(types: [SchemaType::Integer])],
            ['page'],
        )],
        bodyRequired: false,
    ), new RuleSetOptions);

    expect($set->rules['page'])->toBe(['present_with:other', 'integer', 'numeric'])
        ->and($set->whenNotArray)->toBe([])
        ->and($set->stricter)->toHaveCount(1);
});

// A `PATCH` asks for no presence: a `required` name binds none, so a `page` beside `page[*]` is shaped like an optional
// one, and nothing is stricter. A name a `dependentRequired` asks for still binds presence there. `other` is the sibling
// the "all or none" of the other cases names.
it('shapes a plain form name the schema requires beside a wildcard name in a PATCH, with no stricter finding', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: ['multipart/form-data' => objectSchema(
            ['page' => new Schema(types: [SchemaType::Integer]), 'other' => new Schema(types: [SchemaType::String]), 'page[*]' => new Schema(types: [SchemaType::Integer])],
            ['page'],
        )],
    ), new RuleSetOptions);

    expect($set->rules)->toBe(['page' => ['sometimes', 'integer', 'numeric'], 'other' => ['sometimes', 'string']])
        ->and($set->whenNotArray)->toBe(['page' => ['page']])
        ->and($set->dropsArray)->toBe(['page'])
        ->and($set->stricter)->toBe([])
        ->and($set->uncheckedNames)->toBe([]);
});

it('keeps the rule of a plain form name a dependentRequired asks for beside a wildcard name in a PATCH', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: ['multipart/form-data' => new Schema(
            types: [SchemaType::Object],
            properties: ['page' => new Schema(types: [SchemaType::Integer]), 'other' => new Schema(types: [SchemaType::String]), 'page[*]' => new Schema(types: [SchemaType::Integer])],
            dependentRequired: ['other' => ['page']],
        )],
    ), new RuleSetOptions);

    expect($set->rules['page'])->toBe(['present_with:other', 'integer', 'numeric'])
        ->and($set->whenNotArray)->toBe([])
        ->and($set->stricter)->toHaveCount(1);
});

// The same for a required `page` beside `page[size]`: a `PATCH` asks for no presence, so no array stands in for it.
it('does not say an array stands in for a name a PATCH does not require', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: 'patch',
        content: ['multipart/form-data' => objectSchema(
            ['page' => new Schema(types: [SchemaType::Integer]), 'page[size]' => new Schema(types: [SchemaType::Integer])],
            ['page'],
        )],
    ), new RuleSetOptions);

    expect($set->rules['page'])->toBe(['sometimes', 'integer', 'numeric'])
        ->and($set->uncheckedNames)->toBe([]);
});

// An upper name typed `array` is an array itself, and its items arrive at the same level as the name below it, so its
// value cannot be told from the one a form builds for the name below it, and a `Rule::when()` on its shape would never
// run its rules. It keeps the collision.
it('gives no rule to a name typed array beside a name below it', function (SchemaType $type): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => objectSchema([
        'page' => new Schema(types: [$type]),
        'page[size]' => new Schema(types: [SchemaType::Integer]),
    ])]), new RuleSetOptions);

    expect($set->rules)->toBe([])
        ->and($set->whenNotArray)->toBe([])
        ->and(array_keys($set->uncheckedNames))->toBe(['page[size]', 'page'])
        ->and(implode("\n", $set->findings))
        ->toContain('`page[size]` is delivered by a form as `page.size`, below the key `page` that `page` uses')
        ->toContain('`page` is typed `'.$type->value.'`, and a form delivers its items at that same level (the first as `page.0`), '
            .'so the rules for its items would judge `page[size]` as one of them, and no rule can tell an item from it. None is emitted for either');
})->with([SchemaType::Array]);

// Two names under the exact same key keep no rule. A name below them keeps its own, and their key is read by `dto()` only
// when it is not an array.
it('keeps the rule of a name below two names that arrive under one key, and gives the two none', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => objectSchema([
        'user.name' => new Schema(types: [SchemaType::String]),
        'user_name' => new Schema(types: [SchemaType::String]),
        'user_name[x]' => new Schema(types: [SchemaType::Integer]),
    ])]), new RuleSetOptions);

    expect($set->rules)->toBe(['user_name.x' => ['sometimes', 'integer', 'numeric']])
        ->and($set->whenNotArray)->toBe([])
        ->and($set->scalarNames)->toBe(['user_name'])
        ->and(array_keys($set->uncheckedNames))->toBe(['user.name', 'user_name'])
        ->and(implode("\n", $set->findings))->toContain('`user.name` and `user_name` reach Laravel under one name, `user_name`')
        ->and(implode("\n", $set->findings))->not->toContain('is delivered by a form as');
});

// The DTO property of a shaped name is `Optional` only when the contract requires it: the array of the names below it
// stands in for it, so the payload cannot promise it. The rule keeps `required`, and that is not the way an unchecked
// name is kept (no rule, no presence).
it('says a required plain form name is stood in for by the names nested under it', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => objectSchema(
        ['page' => new Schema(types: [SchemaType::Integer]), 'page[size]' => new Schema(types: [SchemaType::Integer])],
        ['page'],
    )]), new RuleSetOptions);
    $optional = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => objectSchema(
        ['page' => new Schema(types: [SchemaType::Integer]), 'page[size]' => new Schema(types: [SchemaType::Integer])],
    )]), new RuleSetOptions);

    expect($set->rules['page'])->toBe(['required', 'integer', 'numeric'])
        ->and(array_keys($set->uncheckedNames))->toBe(['page'])
        ->and($set->uncheckedNames['page'])->toContain('the array a form builds for the names nested under it')
        ->and($set->scalarNames)->toBe(['page'])
        ->and($optional->uncheckedNames)->toBe([])
        ->and($optional->scalarNames)->toBe(['page']);
});

// An optional body asks for each required name once any key is sent, through the keys of the others, and a shaped name
// is a key like another: `page` names `page.size`, and `page.size` names `page`.
it('names the delivered key of the name below a shaped one in an optional body', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['multipart/form-data' => objectSchema(
            ['page' => new Schema(types: [SchemaType::Integer]), 'page[size]' => new Schema(types: [SchemaType::Integer]), 'other' => new Schema(types: [SchemaType::String])],
            ['page', 'page[size]'],
        )],
        bodyRequired: false,
    ), new RuleSetOptions);

    expect($set->rules['page'])->toBe(['present_with:page.size,other', 'integer', 'numeric'])
        ->and($set->rules['page.size'])->toBe(['present_with:page,other', 'integer', 'numeric']);
});

// `dependentRequired: {page: [other]}` gives `other` `present_with:page`, and a form that sends only `page[size]` delivers
// an array under `page`, which `present_with` counts as `page` sent: `other` is asked for where the contract never sees
// `page`. Stricter than the contract, and said so; dropping the dependency would let `page=2` pass without `other`.
// A trigger the contract requires, or a dependent it already requires, makes the contract refuse that request too: nothing
// is stricter there.
it('does not call a shaped name\'s dependency stricter when the contract refuses the request too', function (array $required): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'page' => new Schema(types: [SchemaType::String]),
            'page[b]' => new Schema(types: [SchemaType::String]),
            'other' => new Schema(types: [SchemaType::String]),
        ],
        required: array_values($required),
        dependentRequired: ['page' => ['other']],
    )]), new RuleSetOptions);

    expect($set->stricter)->toBe([]);
})->with([
    'a required trigger' => [['page']],
    'a required dependent' => [['other']],
]);

it('keeps the dependency a shaped name triggers and says it is stricter than the contract', function (string $trigger, string $key): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: [
            $trigger => new Schema(types: [SchemaType::String]),
            $trigger.'[b]' => new Schema(types: [SchemaType::String]),
            'other' => new Schema(types: [SchemaType::String]),
        ],
        dependentRequired: [$trigger => ['other']],
    )]), new RuleSetOptions);

    expect($set->rules['other'])->toBe(['present_with:'.$key, 'string'])
        ->and($set->stricter)->toHaveCount(1)
        ->and($set->stricter[0])->toContain('`'.$trigger.'`')->toContain('`other`')->toContain('array')
        ->and($set->findings)->toContain($set->stricter[0]);
})->with([
    'a plain name' => ['page', 'page'],
    'a bracketed name' => ['filter[a]', 'filter.a'],
]);

// A body that is JSON and a form judges a plain name by shape at the top level too: `page`'s rules judge every scalar
// from either client, and `page[size]` keeps its JSON rule under the literal key `page[size]`, which a form client's
// `page => [size => ...]` never reaches. The array branch is `exclude`: no ruled name sits below `page` here.
it('judges a plain name by shape beside the name a form nests under it in a body that is JSON and a form', function (string $form): void {
    $schema = objectSchema([
        'page' => new Schema(types: [SchemaType::Integer]),
        'page[size]' => new Schema(types: [SchemaType::Integer]),
        'plain' => new Schema(types: [SchemaType::String]),
    ]);
    $set = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $schema,
        $form => $schema,
    ]), new RuleSetOptions);

    expect($set->rules)->toEqual([
        'page' => ['sometimes', new WholeNumber(acceptsText: true), 'numeric'],
        'page[size]' => ['sometimes', new WholeNumber(acceptsText: true), 'numeric'],
        'plain' => ['sometimes', 'string'],
    ])
        ->and($set->whenNotArray)->toBe(['page' => ['page']])
        ->and($set->dropsArray)->toBe(['page'])
        ->and($set->arrayKeys)->toBe([])
        ->and($set->formPaths)->toBe([])
        ->and($set->scalarNames)->toBe([])
        ->and(array_keys($set->uncheckedNames))->toBe(['page[size]'])
        ->and(implode("\n", $set->findings))->not->toContain('is delivered by a form as')
        ->and(implode("\n", $set->findings))->toContain('`page[size]` is a property of a body that is JSON and a form at once');
})->with(['multipart/form-data', 'application/x-www-form-urlencoded']);

// The one thing the shape check cannot do there: `rules()` does not branch on the media type, so a JSON client's array
// under `page` passes and is left out of the validated data, where the contract refuses it. It is a gap the build counts,
// not information, and not a stricter rule.
it('counts the array a JSON client sends under a shaped name as a gap in a body that is JSON and a form', function (): void {
    $schema = objectSchema([
        'page' => new Schema(types: [SchemaType::Integer]),
        'page[size]' => new Schema(types: [SchemaType::Integer]),
    ], ['page']);
    $set = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $schema,
        'multipart/form-data' => $schema,
    ]), new RuleSetOptions);
    $gaps = array_values(array_filter(
        $set->findings,
        static fn (string $finding): bool => str_contains($finding, '{"page": [1]}'),
    ));

    expect($gaps)->toHaveCount(1)
        ->and($gaps[0])->toContain('`page`')->toContain('left out of the validated data')
        ->and($set->information)->not->toContain($gaps[0])
        ->and($set->stricter)->not->toContain($gaps[0])
        ->and($set->leavesUnenforced())->toBeTrue();
});

// A shaped name the contract requires is stood in for by an array from either client, so the DTO cannot promise it. The
// rule keeps `required`, and an optional body still asks a JSON client for it through the required-keys check.
it('keeps the presence of a required shaped name in a body that is JSON and a form, and says an array stands in for it', function (): void {
    $schema = objectSchema([
        'page' => new Schema(types: [SchemaType::Integer]),
        'page[size]' => new Schema(types: [SchemaType::Integer]),
    ], ['page']);
    $required = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $schema,
        'multipart/form-data' => $schema,
    ]), new RuleSetOptions);
    $optional = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $schema,
        'multipart/form-data' => $schema,
    ], bodyRequired: false), new RuleSetOptions);

    expect($required->rules['page'])->toEqual(['required', new WholeNumber(acceptsText: true), 'numeric'])
        ->and($required->requiredOnceSent)->toBe([])
        ->and(array_keys($required->uncheckedNames))->toBe(['page[size]', 'page'])
        ->and($required->uncheckedNames['page'])->toContain('stands in for it')
        ->and($optional->requiredOnceSent)->toBe(['page' => 'required'])
        ->and($optional->whenNotArray)->toBe(['page' => ['page']]);
});

// A name typed `array` or `object` keeps the collision in a body that is JSON and a form as in a form, and so does a
// name PHP rewrites above the names below it: a JSON client sends it under one key and a form client under another, so
// no one shape check holds both.
it('keeps the collision of a typed or rewritten name above a nested name in a body that is JSON and a form', function (array $properties, string $finding): void {
    $schema = objectSchema($properties);
    $set = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $schema,
        'multipart/form-data' => $schema,
    ]), new RuleSetOptions);

    expect($set->rules)->toBe([])
        ->and($set->whenNotArray)->toBe([])
        ->and(implode("\n", $set->findings))->toContain($finding);
})->with([
    'an upper name typed array' => [
        ['page' => new Schema(types: [SchemaType::Array]), 'page[size]' => new Schema(types: [SchemaType::Integer])],
        '`page` is typed `array`, and a form delivers its items at that same level (the first as `page.0`), so the rules for its items '
            .'would judge `page[size]` as one of them, and no rule can tell an item from it. None is emitted for either',
    ],
    'an upper name typed object' => [
        ['page' => new Schema(types: [SchemaType::Object]), 'page[size]' => new Schema(types: [SchemaType::Integer])],
        '`page` is typed `object` in a body that is JSON as well: a JSON client\'s `page` can hold a key `size` of its own, which a form '
            .'client\'s `page[size]` arrives at too, so no rule can tell their values apart. None is emitted for either',
    ],
    'an upper name PHP rewrites' => [
        ['user.name' => new Schema(types: [SchemaType::String]), 'user_name[x]' => new Schema(types: [SchemaType::Integer])],
        'a JSON client sends `user.name` under that key and a form client as `user_name`',
    ],
]);

// Two names under one key keep no rule beside JSON either.
it('gives two names that reach Laravel under one key no rule when the body is also JSON, and names both', function (): void {
    $schema = objectSchema([
        'user.name' => new Schema(types: [SchemaType::String]),
        'user_name' => new Schema(types: [SchemaType::String]),
        'plain' => new Schema(types: [SchemaType::String]),
    ]);
    $set = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $schema,
        'multipart/form-data' => $schema,
    ]), new RuleSetOptions);

    expect($set->rules)->toBe(['plain' => ['sometimes', 'string']])
        ->and(array_keys($set->uncheckedNames))->toEqual(['user.name', 'user_name'])
        ->and(implode("\n", $set->findings))->toContain('`user.name` and `user_name` reach Laravel under one name, `user_name`');
});

// `dependentRequired: {page: [other]}` keeps `present_with:page` in a body that is JSON and a form as in a form: the
// array of a form client's `page[size]` counts as `page` sent, stricter than the contract, and the file says so.
it('keeps the dependency a shaped name triggers in a body that is JSON and a form, and says it is stricter', function (): void {
    $schema = new Schema(
        types: [SchemaType::Object],
        properties: [
            'page' => new Schema(types: [SchemaType::String]),
            'page[b]' => new Schema(types: [SchemaType::String]),
            'other' => new Schema(types: [SchemaType::String]),
        ],
        dependentRequired: ['page' => ['other']],
    );
    $set = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $schema,
        'multipart/form-data' => $schema,
    ]), new RuleSetOptions);

    expect($set->rules['other'])->toBe(['present_with:page', 'string'])
        ->and($set->stricter)->toHaveCount(1)
        ->and($set->stricter[0])->toContain('`page`')->toContain('`other`')->toContain('array')
        ->and($set->findings)->toContain($set->stricter[0]);
});

it('lets two bracketed names share the top-level key they are delivered below', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => objectSchema(
        ['page[size]' => new Schema(types: [SchemaType::Integer]), 'page[number]' => new Schema(types: [SchemaType::Integer])],
    )]), new RuleSetOptions);

    expect($set->rules)->toBe(['page.size' => ['sometimes', 'integer', 'numeric'], 'page.number' => ['sometimes', 'integer', 'numeric']]);
});

it('keeps the rule of a name PHP does not rewrite beside one it does', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => objectSchema(
        ['user.name' => new Schema(types: [SchemaType::String]), 'user_id' => new Schema(types: [SchemaType::Integer])],
    )]), new RuleSetOptions);

    expect($set->rules)->toBe(['user_name' => ['sometimes', 'string'], 'user_id' => ['sometimes', 'integer', 'numeric']]);
});

// An optional body asks for `plain` when any other key is sent, and a form sends `user.name` as
// `user_name`: the sibling is named by the key that carries it.
it('names the delivered key of a sibling an optional body waits on', function (array $media, string $expected): void {
    $schema = objectSchema(
        ['plain' => new Schema(types: [SchemaType::String]), 'user.name' => new Schema(types: [SchemaType::String])],
        ['plain'],
    );
    $set = RuleSetBuilder::for(operationWithInput(
        content: array_fill_keys($media, $schema),
        bodyRequired: false,
    ), new RuleSetOptions);

    expect($set->rules['plain'])->toBe([$expected, 'string']);
})->with([
    'a form' => [['multipart/form-data'], 'present_with:user_name'],
    'JSON' => [['application/json'], 'present_with:user\.name'],
    'both' => [['application/json', 'multipart/form-data'], 'present_with:user\.name,user_name'],
]);

it('names the delivered key of a dependentRequired trigger', function (array $media, string $expected): void {
    $schema = new Schema(
        types: [SchemaType::Object],
        properties: ['user.name' => new Schema(types: [SchemaType::String]), 'email' => new Schema(types: [SchemaType::String])],
        dependentRequired: ['user.name' => ['email']],
    );
    $set = RuleSetBuilder::for(operationWithInput(content: array_fill_keys($media, $schema)), new RuleSetOptions);

    expect($set->rules['email'])->toBe([$expected, 'string']);
})->with([
    'a form' => [['application/x-www-form-urlencoded'], 'present_with:user_name'],
    'JSON' => [['application/json'], 'present_with:user\.name'],
    'both' => [['application/json', 'application/x-www-form-urlencoded'], 'present_with:user\.name,user_name'],
]);

// The trigger of a `dependentRequired` that has no rule loses what it asked for, and the finding
// says which dependency: once, where it used to be said twice and about the name alone.
it('says once which dependency a trigger without a rule loses', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'a b' => new Schema(types: [SchemaType::String]),
            'a.b' => new Schema(types: [SchemaType::String]),
            'email' => new Schema(types: [SchemaType::String]),
        ],
        dependentRequired: ['a b' => ['email']],
    )]), new RuleSetOptions);

    expect($set->rules['email'])->toBe(['sometimes', 'string'])
        ->and(substr_count(implode("\n", $set->findings), 'would make `email` required'))->toBe(1)
        ->and(implode("\n", $set->findings))->toContain('`a b` would make `email` required');
});

// A name that a form client sends under another key loses its presence rule, and the contract asks for it
// differently when it is required and when only a trigger makes it so.
it('words what a mixed body loses for a required name and for a dependent one', function (): void {
    $schema = new Schema(
        types: [SchemaType::Object],
        properties: [
            'user.name' => new Schema(types: [SchemaType::String]),
            'a.b' => new Schema(types: [SchemaType::String]),
            'trigger' => new Schema(types: [SchemaType::String]),
        ],
        required: ['user.name'],
        dependentRequired: ['trigger' => ['a.b']],
    );
    $findings = implode("\n", RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $schema,
        'multipart/form-data' => $schema,
    ]), new RuleSetOptions)->findings);

    expect($findings)->toContain('The contract requires it, and a presence rule')
        ->and($findings)->toContain('The contract requires it when `trigger` is sent, and a presence rule')
        ->and(substr_count($findings, 'The contract requires it, and'))->toBe(1)
        ->and($findings)->toContain('a JSON body that sends the trigger and leaves it out is accepted');
});

// The closed root accepts the head PHP delivers a bracketed name under, so the head gets a rule of
// its own that closes it to the keys the contract declares below it.
it('closes the head of a bracketed name in a closed form body', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'page[size]' => new Schema(types: [SchemaType::Integer]),
            'page[number]' => new Schema(types: [SchemaType::Integer]),
            'q' => new Schema(types: [SchemaType::String]),
        ],
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect($set->rules['page'])->toBe(['sometimes', 'array:size,number'])
        ->and($set->closedKeys)->toBe(['page', 'q'])
        ->and(implode("\n", $set->findings))->not->toContain('closed to its declared names');
});

// A bracketed name closes every level above its leaf, so `filter[evil]=1`, `filter=abc` and
// `filter[created][lt]=5` are refused, while every name the contract declares still fits.
it('closes every level above a name bracketed more than once', function (array $properties, array $expected): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: array_map(static fn (): Schema => new Schema(types: [SchemaType::Integer]), array_flip($properties)),
        additionalProperties: false,
    )]), new RuleSetOptions);

    foreach ($expected as $key => $rule) {
        expect($set->rules[$key] ?? null)->toBe($rule);
    }

    expect($set->closedKeys)->toBe(['filter'])
        ->and(implode("\n", $set->findings))->not->toContain('so the key check accepts `filter`');
})->with([
    'the deep name alone' => [
        ['filter[created][gte]'],
        ['filter' => ['sometimes', 'array:created'], 'filter.created' => ['sometimes', 'array:gte']],
    ],
    'beside a one-level sibling' => [
        ['filter[created][gte]', 'filter[x]'],
        ['filter' => ['sometimes', 'array:created,x'], 'filter.created' => ['sometimes', 'array:gte']],
    ],
]);

it('leaves open a level whose key array: cannot name, and says so', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: ['filter[a,b][gte]' => new Schema(types: [SchemaType::Integer])],
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect($set->rules)->not->toHaveKey('filter')
        ->and(implode("\n", $set->findings))->toContain('so the key check accepts `filter`');
});

// The collision finding already names both names, and the contract declares the key the other one arrives
// under, so saying the check accepts a key "the contract does not declare" would be wrong.
it('does not say a closed body accepts a key it declares, when two names collide', function (array $properties, string $finding, array $media): void {
    $schema = new Schema(
        types: [SchemaType::Object],
        properties: array_map(static fn (): Schema => new Schema(types: [SchemaType::String]), array_flip($properties)),
        additionalProperties: false,
    );
    $set = RuleSetBuilder::for(operationWithInput(content: array_fill_keys($media, $schema)), new RuleSetOptions);

    expect(implode("\n", $set->findings))->not->toContain('closed to its declared names')
        ->and(implode("\n", $set->findings))->toContain($finding);
})->with([
    'a dotted and a plain name' => [['user.name', 'user_name'], 'reach Laravel under one name', ['multipart/form-data']],
    // A body that is JSON as well never closes a level, so the trio has no level to name: its finding is the collision.
    'the trio in a body that is JSON and a form' => [['a', 'a[c]', 'a[c]x'], '`a[c]` and `a[c]x` reach Laravel under one name, `a.c`', ['application/json', 'multipart/form-data']],
]);

// A name above the names PHP nests under it keeps its rules, and a closed body closes the level it is delivered at through
// the array branch of its shape check: a value sits there (`page=2`), so a rule of its own would refuse it, but the array
// a form builds for the names below holds only the keys the contract declares. Nothing is left for the key check to accept.
it('closes the level a shaped name is delivered at through its array branch in a closed body', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: ['page' => new Schema(types: [SchemaType::Integer]), 'page[size]' => new Schema(types: [SchemaType::Integer])],
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect($set->rules)->toBe(['page' => ['sometimes', 'integer', 'numeric'], 'page.size' => ['sometimes', 'integer', 'numeric']])
        ->and($set->whenNotArray)->toBe(['page' => ['page']])
        ->and($set->arrayKeys)->toBe(['page' => ['size']])
        ->and($set->dropsArray)->toBe([])
        ->and($set->closedKeys)->toBe(['page'])
        ->and(implode("\n", $set->findings))->not->toContain('closed to its declared names');
});

// A key `array:` cannot name (a comma in it) leaves the array branch as `array` and the level open, as it does for a name
// that is no shaped one, and the finding says what the key check accepts there.
it('leaves the array branch of a shaped name open when a key below it holds a comma, and says so', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: ['page' => new Schema(types: [SchemaType::Integer]), 'page[a,b]' => new Schema(types: [SchemaType::Integer])],
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect($set->whenNotArray)->toBe(['page' => ['page']])
        ->and($set->arrayKeys)->toBe([])
        ->and(implode("\n", $set->findings))->toContain('so the key check accepts `page`');
});

// A `*` name delivered below a shaped name: the key check of its level cannot name a `*` key (Laravel hides it behind a
// placeholder), so the level keeps the plain `array` branch and the finding says what the key check accepts there.
it('leaves the level a star name is delivered below a shaped name open, and says so', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'page' => new Schema(types: [SchemaType::Integer]),
            'page[size]' => new Schema(types: [SchemaType::Integer]),
            'page[*]' => new Schema(types: [SchemaType::Integer]),
        ],
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect($set->whenNotArray)->toBe(['page' => ['page']])
        ->and($set->arrayKeys)->toBe([])
        ->and($set->dropsArray)->toBe([])
        ->and(implode("\n", $set->findings))->toContain('`page[*]` as `page`, so the key check accepts `page`');
});

// A name beside only a star name, in a closed body: shaping it would leave its level open (the `*` key cannot be named in
// `array:`), and the contract refuses `page[evil]`, so it keeps its plain rule and the file says that is stricter.
it('keeps the plain rule of a name beside only a star name in a closed body, with a stricter finding', function (): void {
    $properties = ['page' => new Schema(types: [SchemaType::Integer]), 'page[*]' => new Schema(types: [SchemaType::Integer])];
    $closed = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: $properties,
        additionalProperties: false,
    )]), new RuleSetOptions);
    $open = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(types: [SchemaType::Object], properties: $properties)]), new RuleSetOptions);

    expect($closed->rules)->toBe(['page' => ['sometimes', 'integer', 'numeric']])
        ->and($closed->whenNotArray)->toBe([])
        ->and($closed->scalarNames)->toBe([])
        ->and(implode("\n", $closed->findings))->toContain('Judging `page` by shape would leave the level below it open')
        ->and($open->whenNotArray)->toBe(['page' => ['page']])
        ->and($open->dropsArray)->toBe(['page'])
        ->and(implode("\n", $open->findings))->not->toContain('Judging `page` by shape');
});

// A required name is stood in for by the array a form builds for the names nested under it, whether or not any of them
// has a rule: `page[x]` is an array, so `page[x]` and `page[x][y]` are withheld, and `dto()` still has no `page`.
it('says the array of withheld names stands in for a required shaped name', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'page' => new Schema(types: [SchemaType::Integer]),
            'page[x]' => new Schema(types: [SchemaType::Array]),
            'page[x][y]' => new Schema(types: [SchemaType::Integer]),
        ],
        required: ['page'],
    )]), new RuleSetOptions);

    expect($set->uncheckedNames['page'])->toContain('stands in for it')
        ->and($set->dropsArray)->toBe(['page']);
});

it('leaves the head of a bracketed name open when the body is open', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => objectSchema(
        ['page[size]' => new Schema(types: [SchemaType::Integer])],
    )]), new RuleSetOptions);

    expect(array_keys($set->rules))->toBe(['page.size']);
});

// `filter[a]` is `filter => [a => ...]` and `filter[a][b]` is `filter => [a => [b => ...]]`: the second lands below the
// key the first uses, whatever the depth, so the first keeps its rules behind a shape check and the second keeps its
// own. No finding for the pair, and none for names that only share a level or start alike.
it('judges a bracketed name below another bracketed name, whatever the depth', function (bool $closed, array $names, array $kept): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: array_map(static fn (): Schema => new Schema(types: [SchemaType::Integer]), array_flip($names)),
        additionalProperties: $closed ? false : null,
    )]), new RuleSetOptions);

    expect(array_keys($set->rules))->toBe($kept)
        ->and($set->uncheckedNames)->toBe([])
        ->and(array_filter($set->findings, static fn (string $finding): bool => str_contains($finding, 'is delivered by a form as')))->toBe([]);
})->with([
    'an open body' => [false, ['filter[a]', 'filter[a][b]'], ['filter.a', 'filter.a.b']],
    // The closing rule of `filter` is written after the rules of the names themselves.
    'a closed body' => [true, ['filter[a]', 'filter[a][b]'], ['filter.a', 'filter.a.b', 'filter']],
    'a chain of three' => [false, ['filter', 'filter[a]', 'filter[a][b]'], ['filter', 'filter.a', 'filter.a.b']],
    'siblings at depth' => [false, ['filter[a][b]', 'filter[a][c]'], ['filter.a.b', 'filter.a.c']],
    'a name that only starts like the other' => [false, ['filter[a]', 'filter[ab][c]'], ['filter.a', 'filter.ab.c']],
]);

// A form and JSON client share one rule set: `filter[a]` stays a literal key for JSON, which Laravel reads `[` in as a
// plain character, so nothing collides there, and the JSON client keeps both type checks.
it('keeps the literal rule keys of names below one another in a body that is JSON and a form', function (bool $closed): void {
    $schema = new Schema(
        types: [SchemaType::Object],
        properties: [
            'filter[a]' => new Schema(types: [SchemaType::String]),
            'filter[a][b]' => new Schema(types: [SchemaType::Integer]),
            ...($closed ? ['filter[c]' => new Schema(types: [SchemaType::Integer])] : []),
        ],
        additionalProperties: $closed ? false : null,
    );
    $set = RuleSetBuilder::for(operationWithInput(content: [
        'application/json' => $schema,
        'multipart/form-data' => $schema,
    ]), new RuleSetOptions);

    expect($set->rules)->toEqual([
        'filter[a]' => ['sometimes', 'string'],
        'filter[a][b]' => ['sometimes', new WholeNumber(acceptsText: true), 'numeric'],
        ...($closed ? ['filter[c]' => ['sometimes', new WholeNumber(acceptsText: true), 'numeric']] : []),
    ])
        ->and($set->rules)->not->toHaveKey('filter')
        ->and(array_keys($set->uncheckedNames))->toBe(['filter[a]', 'filter[a][b]', ...($closed ? ['filter[c]'] : [])])
        ->and(implode("\n", $set->findings))->not->toContain('is delivered by a form as');
})->with(['an open body' => [false], 'a closed body' => [true]]);

// The levels above a name judged by shape close like those above any bracketed name, and the level a shaped name is
// delivered at closes through its array branch, with the keys declared below it: `filter.a` is `array:b`, and `filter`
// is `array:a,c`. A collision that leaves no rule to carry the keys keeps its finding.
it('closes every level above a shaped name, the level it is delivered at through its array branch', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: array_map(
            static fn (): Schema => new Schema(types: [SchemaType::Integer]),
            array_flip(['filter[a]', 'filter[a][b]', 'filter[c]']),
        ),
        additionalProperties: false,
    )]), new RuleSetOptions);

    // `toEqual`: the closing rule is written after the rules of the names themselves.
    expect($set->rules)->toEqual([
        'filter' => ['sometimes', 'array:a,c'],
        'filter.a' => ['sometimes', 'integer', 'numeric'],
        'filter.a.b' => ['sometimes', 'integer', 'numeric'],
        'filter.c' => ['sometimes', 'integer', 'numeric'],
    ])
        ->and($set->whenNotArray)->toBe(['filter.a' => ['filter', 'a']])
        ->and($set->arrayKeys)->toBe(['filter.a' => ['b']])
        ->and($set->closedKeys)->toBe(['filter'])
        ->and(implode("\n", $set->findings))->not->toContain('closed to its declared names');
});

// `ids[]` is read as `ids.0`, so `array:0` on the array branch would refuse a second `ids[]` value, which the body accepted
// before and which an open body still accepts (the append is a separate matter). The level stays open and the file says
// what the key check then accepts.
it('leaves the level of a shaped name open when the name below it is appended to, and says so', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: ['ids' => new Schema(types: [SchemaType::Integer]), 'ids[]' => new Schema(types: [SchemaType::Integer])],
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect($set->whenNotArray)->toBe(['ids' => ['ids']])
        ->and($set->arrayKeys)->toBe([])
        ->and(implode("\n", $set->findings))->toContain('a form delivers `ids[]` as `ids`, so the key check accepts `ids`');
});

it('closes the levels above two names delivered under one bracketed key', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: array_map(
            static fn (): Schema => new Schema(types: [SchemaType::Integer]),
            array_flip(['a[c]', 'a[c]x']),
        ),
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect($set->rules)->toEqual(['a' => ['sometimes', 'array:c'], 'a.c' => ['exclude']])
        ->and($set->whenNotArray)->toBe([])
        ->and($set->closedKeys)->toBe(['a'])
        ->and(implode("\n", $set->findings))->toContain('`a[c]` and `a[c]x` reach Laravel under one name, `a.c`')
        ->and(implode("\n", $set->findings))->not->toContain('closed to its declared names');
});

// Why: `a.c` has a rule below it (`a.c.d`), so `exclude` alone would drop the array `a[c][d]` arrives as. It is judged by
// shape instead: a value that is not an array is left out, and the array holds the keys declared below it, which is
// what closes the level the shared key opened.
it('judges by shape a key of a closed form level that only a name below it has a rule for', function (): void {
    $built = static fn (array $names): RuleSet => RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: array_map(
            static fn (): Schema => new Schema(types: [SchemaType::Integer]),
            array_flip($names),
        ),
        additionalProperties: false,
    )]), new RuleSetOptions);

    $set = $built(['a[c]', 'a[c]x', 'a[c][d]']);

    expect($set->rules['a.c'])->toBe(['exclude'])
        ->and($set->whenNotArray['a.c'])->toBe(['a', 'c'])
        ->and($set->arrayKeys['a.c'])->toBe(['d'])
        ->and($set->dropsArray)->not->toContain('a.c')
        ->and(implode("\n", $set->findings))->not->toContain('so the key check accepts `a.c`')
        ->and($set->unenforced['additionalProperties'] ?? [])->toBe([]);

    // A dot in the key is escaped in the rule key, and the path stays the one PHP delivers.
    $dotted = $built(['b[x.y][c]', 'b[x.y][c]x', 'b[x.y][c][d]']);

    expect($dotted->whenNotArray['b.x\.y.c'])->toBe(['b', 'x.y', 'c']);

    // A `*` name below the shared key has no key `array:` can name, so that level stays open and the file says so.
    $star = $built(['a[c]', 'a[c]x', 'a[c][d]', 'a[c][*]']);

    expect($star->arrayKeys)->not->toHaveKey('a.c')
        ->and(implode("\n", $star->findings))->toContain('so the key check accepts `a.c`');
});

// Why: a declared `a` keeps its own rule, whose array branch is the one place that can close the level `a`. The pair below
// it holds the shared key there (`array:c`), and a ruled name beside the pair adds its own, so the contract's
// `a[c]=1&a[d]=5` is not refused, and the shared key is dropped from the data.
it('holds the keys of names that collide below a declared name in its array branch', function (): void {
    $built = static fn (array $names): RuleSet => RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: array_map(
            static fn (): Schema => new Schema(types: [SchemaType::Integer]),
            array_flip($names),
        ),
        additionalProperties: false,
    )]), new RuleSetOptions);

    $trio = $built(['a', 'a[c]', 'a[c]x']);

    expect($trio->arrayKeys)->toBe(['a' => ['c']])
        ->and($trio->dropsArray)->toBe(['a'])
        ->and(implode("\n", $trio->findings))->not->toContain('so the key check accepts `a`')
        ->and($trio->unenforced['additionalProperties'] ?? [])->toBe([]);

    $beside = $built(['a', 'a[c]', 'a[c]x', 'a[d]']);

    expect($beside->arrayKeys)->toBe(['a' => ['c', 'd']])
        ->and($beside->rules['a.c'])->toBe(['exclude'])
        ->and($beside->unenforced['additionalProperties'] ?? [])->toBe([]);
});

// A name the collision step withholds below a declared name typed `array` leaves the level it is delivered at open, since
// the declared name keeps no shape check there. The closed body used to say nothing about it; it now says the key check
// accepts that level, as it does for `ids` beside an integer `ids[]`, and the doctor counts the gap.
it('says a closed form body accepts the key a name typed array is delivered at, below it', function (array $properties, string $finding): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: $properties,
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect(implode("\n", $set->findings))->toContain($finding)
        ->and($set->unenforced['additionalProperties'])->toBe(['The body itself']);
})->with([
    'a name typed array, an appended name below it' => [
        ['ids' => new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::Integer])), 'ids[]' => new Schema(types: [SchemaType::Integer])],
        'a form delivers `ids[]` as `ids`, so the key check accepts `ids`',
    ],
    'a declared name above a name typed array' => [
        ['x' => new Schema(types: [SchemaType::Integer]), 'x[b]' => new Schema(types: [SchemaType::Array]), 'x[b][c]' => new Schema(types: [SchemaType::Integer])],
        'a form delivers `x[b][c]` as `x.b`, so the key check accepts `x.b`',
    ],
]);

// A form delivers an object only as an array, so a name typed `object` and the names a form nests under it are judged by
// one array without contradiction: the object keeps the rules it has alone, and each nested name keeps the rule keyed by
// the path PHP delivers it under. An open object's level is its own, so nothing is said about it.
it('judges a name typed object and the names a form nests under it', function (array $properties, bool $closed, array $rules): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: $properties,
        additionalProperties: $closed ? false : null,
    )]), new RuleSetOptions);

    expect($set->rules)->toBe($rules)
        ->and($set->uncheckedNames)->toBe([])
        ->and(implode("\n", $set->findings))->not->toContain('delivered by a form as');
})->with(function (): array {
    $object = new Schema(types: [SchemaType::Object]);
    $integer = new Schema(types: [SchemaType::Integer]);

    return [
        'a nested object, closed body' => [
            ['x[b]' => $object, 'x[b][c]' => $integer],
            true,
            ['x.b' => ['sometimes', 'array'], 'x.b.c' => ['sometimes', 'integer', 'numeric'], 'x' => ['sometimes', 'array:b']],
        ],
        'a nested object, open body' => [
            ['x[b]' => $object, 'x[b][c]' => $integer],
            false,
            ['x.b' => ['sometimes', 'array'], 'x.b.c' => ['sometimes', 'integer', 'numeric']],
        ],
        'at the top level, closed body' => [
            ['p' => $object, 'p[s]' => $integer],
            true,
            ['p' => ['sometimes', 'array'], 'p.s' => ['sometimes', 'integer', 'numeric']],
        ],
    ];
});

// A closed object takes its own properties and the keys the names below it are delivered at, in an open body as in a
// closed one. Below a closed object, a key no rule judges (the shared key of a collided pair) is still left out.
it('closes the level of a closed object to its properties and the keys of the names below it', function (bool $closedBody): void {
    $integer = new Schema(types: [SchemaType::Integer]);
    $closed = new Schema(types: [SchemaType::Object], properties: ['d' => $integer], additionalProperties: false);
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: ['x[b]' => $closed, 'x[b][c]' => $integer],
        additionalProperties: $closedBody ? false : null,
    )]), new RuleSetOptions);

    expect($set->rules['x.b'])->toBe(['sometimes', 'array:d,c'])
        ->and($set->rules['x.b.c'])->toBe(['sometimes', 'integer', 'numeric']);
})->with(['an open body' => false, 'a closed body' => true]);

// A `*` key and an appended key are keys the key check of a closed object cannot name (Laravel hides a `*` in a data key behind
// a placeholder, and `array:0` refuses a second appended value), so its level stays open, in an open body as in a closed one,
// and the finding says that undeclared keys are not refused.
it('keeps the level of a closed object open when a name below it is a * name or appends', function (string $below, bool $closedBody): void {
    $integer = new Schema(types: [SchemaType::Integer]);
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'p' => new Schema(types: [SchemaType::Object], additionalProperties: false),
            'p[s]' => $integer,
            $below => $integer,
        ],
        additionalProperties: $closedBody ? false : null,
    )]), new RuleSetOptions);

    expect($set->rules['p'])->toBe(['sometimes', 'array'])
        ->and($set->rules['p.s'])->toBe(['sometimes', 'integer', 'numeric'])
        ->and($set->unenforced['additionalProperties'])->toContain('`p`')
        ->and(implode("\n", $set->findings))
        ->toContain('`p` forbids undeclared keys, but a form delivers `'.$below.'` at a key of it that Laravel cannot name in `array:`');
})->with([
    'a * name' => 'p[*]',
    'an appended name' => 'p[]',
    'a name with a * inside a key' => 'p[a*b]',
    'a * name below another key' => 'p[a][*]',
])->with(['an open body' => false, 'a closed body' => true]);

it('leaves out the shared key of a collided pair below a closed object in a closed body', function (): void {
    $integer = new Schema(types: [SchemaType::Integer]);
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'x[b]' => new Schema(types: [SchemaType::Object], properties: ['d' => $integer], additionalProperties: false),
            'x[b][c]' => $integer,
            'x[b][c]x' => $integer,
        ],
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect($set->rules['x.b'])->toBe(['sometimes', 'array:d,c'])
        ->and($set->rules['x.b.c'])->toBe(['exclude']);
});

// An object's level is its own rule's: the closing loop neither leaves it open for a value nor replaces the rule, so a
// closed body says nothing more about it, and the name above it keeps only the key `b`.
it('says nothing more about the level of a name typed object in a closed form body', function (): void {
    $object = new Schema(types: [SchemaType::Object]);
    $integer = new Schema(types: [SchemaType::Integer]);
    $built = static fn (array $properties): RuleSet => RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: $properties,
        additionalProperties: false,
    )]), new RuleSetOptions);

    $top = $built(['p' => $object, 'p[s]' => $integer]);
    $below = $built(['x' => $integer, 'x[b]' => $object, 'x[b][c]' => $integer]);

    expect(implode("\n", $top->findings))->not->toContain('so the key check accepts')
        ->and($top->unenforced['additionalProperties'] ?? [])->toBe([])
        ->and(implode("\n", $below->findings))->not->toContain('so the key check accepts')
        ->and($below->unenforced['additionalProperties'] ?? [])->toBe([])
        ->and($below->arrayKeys)->toBe(['x' => ['b']])
        ->and($below->dropsArray)->toBe([]);
});

// The array a form builds for the names nested under an object stands in for the object. A required object is satisfied
// by the nested names alone, which a form needs (it cannot send an empty object), and the file says so. Two cases ask for
// more than the contract: the names an object makes required, and the keys an optional object requires, when only the
// nested names are sent. Both are counted, under the entry that says the request is stricter.
it('says what the array of the names nested under an object stands in for, and where it asks for more', function (): void {
    $integer = new Schema(types: [SchemaType::Integer]);
    /**
     * @param  list<string>  $required
     * @param  array<string, list<string>>  $dependentRequired
     * @param  array<string, Schema>  $more
     */
    $built = static fn (Schema $object, array $required = [], array $dependentRequired = [], string $method = 'post', array $more = []): RuleSet => RuleSetBuilder::for(operationWithInput(
        method: $method,
        content: ['multipart/form-data' => new Schema(
            types: [SchemaType::Object],
            properties: ['x[b]' => $object, 'x[b][c]' => $integer, ...$more],
            required: array_values($required),
            dependentRequired: $dependentRequired,
        )],
    ), new RuleSetOptions);
    $plain = new Schema(types: [SchemaType::Object]);
    $requiring = new Schema(types: [SchemaType::Object], properties: ['d' => $integer], required: ['d']);

    $required = $built($plain, required: ['x[b]']);

    expect($required->uncheckedNames['x[b]'])->toContain('stands in for it')
        ->and($required->rules['x.b'])->toBe(['present', 'array'])
        ->and($required->unenforced)->toBe([]);

    expect($built($plain, required: ['x[b]'], method: 'patch')->uncheckedNames)->not->toHaveKey('x[b]');

    $trigger = $built($plain, dependentRequired: ['x[b]' => ['y']], more: ['y' => $integer]);

    expect($trigger->unenforced)->toBe([RuleWalk::STRICTER_REQUIRED => ['`y`']])
        ->and(implode("\n", $trigger->findings))->toContain('`x[b]` would make `y` required')
        ->and(implode("\n", $trigger->findings))->toContain('leaving the dependency out would accept `x[b]` without `y`, which the contract refuses.')
        ->and($trigger->stricter)->toBe([]);

    // The contract refuses a request that leaves out a required object, or a dependent it already requires, so the
    // dependency asks for nothing more there. A partial body asks for no presence, so its names count again.
    expect($built($plain, required: ['x[b]'], dependentRequired: ['x[b]' => ['y']], more: ['y' => $integer])->unenforced)->toBe([])
        ->and($built($plain, required: ['y'], dependentRequired: ['x[b]' => ['y']], more: ['y' => $integer])->unenforced)->toBe([])
        ->and($built($plain, required: ['y'], dependentRequired: ['x[b]' => ['y', 'z']], more: ['y' => $integer, 'z' => $integer])->unenforced)
        ->toBe([RuleWalk::STRICTER_REQUIRED => ['`z`']])
        ->and($built($plain, required: ['x[b]', 'y'], dependentRequired: ['x[b]' => ['y']], method: 'patch', more: ['y' => $integer])->unenforced)
        ->toBe([RuleWalk::STRICTER_REQUIRED => ['`y`']]);

    $keys = $built($requiring);

    expect($keys->unenforced)->toBe([RuleWalk::STRICTER_REQUIRED => ['`x[b].d`']])
        ->and(implode("\n", $keys->findings))->toContain('`x[b]` requires `d`')
        ->and($keys->leavesUnenforced())->toBeTrue();

    // A required object is refused when it is left out whatever it holds, so what it requires is not stricter.
    expect($built($requiring, required: ['x[b]'])->unenforced)->toBe([]);

    // A partial body asks for no presence, so its object is optional and its required keys are asked for too.
    expect($built($requiring, required: ['x[b]'], method: 'patch')->unenforced)->toBe([RuleWalk::STRICTER_REQUIRED => ['`x[b].d`']]);
});

// The gap names the keys `required_array_keys` asks for, which is not the whole `required` list: a key a rule cannot
// name (a dot or a comma in it) or that a client never sends (`readOnly`) is not asked for, so it is no gap.
it('counts only the keys an object requires that the request asks for', function (): void {
    $integer = new Schema(types: [SchemaType::Integer]);
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'x[b]' => new Schema(
                types: [SchemaType::Object],
                properties: ['d' => $integer, 'id' => new Schema(types: [SchemaType::Integer], readOnly: true), 'a.b' => $integer],
                required: ['d', 'id', 'a.b'],
            ),
            'x[b][c]' => $integer,
        ],
    )]), new RuleSetOptions);

    expect($set->unenforced[RuleWalk::STRICTER_REQUIRED])->toBe(['`x[b].d`']);
});

// An object that declares the key a nested name is delivered at gets the same array there as that name: two values at
// one key, as for two collided names. A map's rule for every other key judges the nested name too. Both keep the
// collision, as an `array` does. A map that allows any value judges nothing, so it is an open object.
it('keeps the collision of a name typed object that declares the key a nested name enters it at, or judges every key as a map', function (): void {
    $integer = new Schema(types: [SchemaType::Integer]);
    $string = new Schema(types: [SchemaType::String]);
    $built = static fn (Schema $object): RuleSet => RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: ['x[b]' => $object, 'x[b][c]' => $string],
    )]), new RuleSetOptions);

    $declares = $built(new Schema(types: [SchemaType::Object], properties: ['c' => $string]));

    expect($declares->rules)->toBe([])
        ->and(array_keys($declares->uncheckedNames))->toBe(['x[b][c]', 'x[b]'])
        ->and(implode("\n", $declares->findings))
        ->toContain('`x[b]` is typed `object` and declares `c` itself, which a form delivers at the same key as `x[b][c]`, so no rule can tell '
            .'their values apart. None is emitted for either');

    // A key only the object's own `dependentRequired` names is a claim of its own too: the nested name's rule would overwrite
    // the `present_with` the object's walk writes for it.
    $dependent = $built(new Schema(types: [SchemaType::Object], properties: ['d' => $integer], dependentRequired: ['d' => ['c']]));

    expect($dependent->rules)->toBe([])
        ->and(array_keys($dependent->uncheckedNames))->toBe(['x[b][c]', 'x[b]'])
        ->and(implode("\n", $dependent->findings))
        ->toContain('`x[b]` is typed `object` and declares `c` itself, which a form delivers at the same key as `x[b][c]`');

    $map = $built(new Schema(types: [SchemaType::Object], additionalPropertiesSchema: $integer));
    $mapWithProperty = $built(new Schema(types: [SchemaType::Object], properties: ['d' => $integer], additionalPropertiesSchema: $integer));

    foreach ([$map, $mapWithProperty] as $set) {
        expect($set->rules)->toBe([])
            ->and(array_keys($set->uncheckedNames))->toBe(['x[b][c]', 'x[b]'])
            ->and($set->unenforced['type'])->toContain('`x[b]`', '`x[b][c]`')
            ->and(implode("\n", $set->findings))
            ->toContain('`x[b]` is typed `object` with a schema for every other key, and a form delivers `x[b][c]` among those keys, so the rule '
                .'for them would judge `x[b][c]` as one of them, and no rule can tell its value from theirs. None is emitted for either');
    }

    $anyValue = $built(new Schema(types: [SchemaType::Object], additionalPropertiesSchema: new Schema));

    expect($anyValue->rules)->toBe(['x.b' => ['sometimes', 'array'], 'x.b.c' => ['sometimes', 'string']]);
});

// An object inside a collided group stays withheld, and the name below it keeps its own rule, as a name below any
// collided pair does. A required object that an array above withholds keeps the collision's reason, not the stand-in,
// whichever order the names are declared in.
it('keeps the rule of a name below an object that collides with another name, in any declaration order', function (): void {
    $integer = new Schema(types: [SchemaType::Integer]);
    $object = new Schema(types: [SchemaType::Object]);

    $pair = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: ['x[b]' => $object, 'x[b]y' => $object, 'x[b][c]' => $integer],
    )]), new RuleSetOptions);

    expect($pair->rules['x.b.c'])->toBe(['sometimes', 'integer', 'numeric'])
        ->and(array_keys($pair->uncheckedNames))->toBe(['x[b]', 'x[b]y']);

    foreach ([['x[b][c]', 'x[b]', 'x'], ['x', 'x[b]', 'x[b][c]']] as $order) {
        $types = ['x[b][c]' => $integer, 'x[b]' => $object, 'x' => new Schema(types: [SchemaType::Array])];
        $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
            types: [SchemaType::Object],
            properties: array_combine($order, array_map(static fn (string $name): Schema => $types[$name], $order)),
            required: ['x[b]'],
        )]), new RuleSetOptions);

        expect($set->uncheckedNames['x[b]'])->toContain('another name in the body reaches Laravel under the same key')
            ->and($set->uncheckedNames['x[b]'])->not->toContain('stands in for it')
            ->and($set->unenforced['required'])->toContain('`x[b]`')
            ->and($set->rules)->toBe([]);
    }
});

// Why: the array branch of a declared `a` ends in `exclude`, which removes `a` from the data before a rule written after it
// judges a level below it. Laravel judges the rules in the order they are written, so the key check of `a.b` is written
// before the rule of `a`: it still runs, and the body has nothing left unchecked below `a`.
it('writes the key check of a level below a declared name before the rule that drops it', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'a' => new Schema(types: [SchemaType::Integer]),
            'a[b][c]' => new Schema(types: [SchemaType::Integer]),
            'a[b][c]x' => new Schema(types: [SchemaType::Integer]),
        ],
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect($set->dropsArray)->toBe(['a'])
        ->and($set->rules['a.b'])->toBe(['sometimes', 'array:c'])
        ->and($set->rules)->not->toHaveKey('a.b.c')
        ->and(array_keys($set->rules))->toBe(['a.b', 'a'])
        ->and(implode("\n", $set->findings))->not->toContain('so the key check accepts `a.b`')
        ->and($set->unenforced['additionalProperties'] ?? [])->toBe([]);
});

// Every level below a dropped one is written before it, in the order the levels go down.
it('writes every level below a declared name before the rule that drops it', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'a' => new Schema(types: [SchemaType::Integer]),
            'a[b][c][d]' => new Schema(types: [SchemaType::Integer]),
            'a[b][c][d]x' => new Schema(types: [SchemaType::Integer]),
        ],
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect(array_keys($set->rules))->toBe(['a.b', 'a.b.c', 'a']);
});

// With every collided name untyped, nothing else is left unchecked once the level is closed and the shared key is
// dropped, so the doctor has nothing to report where it used to report the key check.
it('leaves nothing unenforced when a closed form body drops the shared key a name below it judges', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: [
            'a[c]' => new Schema,
            'a[c]x' => new Schema,
            'a[c][d]' => new Schema(types: [SchemaType::Integer]),
        ],
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect($set->unenforced)->not->toHaveKey('additionalProperties');
});

// `user.name` and `user_name` are one key once PHP has delivered them, so the closed root takes the
// second for the first, and the file says so.
it('says what a closed form body accepts that the contract does not', function (array $media): void {
    $schema = new Schema(
        types: [SchemaType::Object],
        properties: ['user.name' => new Schema(types: [SchemaType::String]), 'plain' => new Schema(types: [SchemaType::String])],
        additionalProperties: false,
    );
    $set = RuleSetBuilder::for(operationWithInput(content: array_fill_keys($media, $schema)), new RuleSetOptions);

    expect(implode("\n", $set->findings))
        ->toContain('The body is closed to its declared names, but a form delivers `user.name` as `user_name`')
        ->toContain('so the key check accepts `user_name`');
})->with([
    'a form' => [['multipart/form-data']],
    'JSON and a form' => [['application/json', 'multipart/form-data']],
]);

it('says nothing of a closed body whose names PHP leaves alone', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => new Schema(
        types: [SchemaType::Object],
        properties: ['plain' => new Schema(types: [SchemaType::String])],
        additionalProperties: false,
    )]), new RuleSetOptions);

    expect(implode("\n", $set->findings))->not->toContain('closed to its declared names');
});

it('closes a form body to the name PHP gives a key, and a mixed body to both', function (): void {
    $schema = new Schema(
        types: [SchemaType::Object],
        properties: ['user.name' => new Schema(types: [SchemaType::String]), 'plain' => new Schema(types: [SchemaType::String])],
        additionalProperties: false,
    );

    expect(RuleSetBuilder::for(operationWithInput(content: ['multipart/form-data' => $schema]), new RuleSetOptions)->closedKeys)
        ->toBe(['user_name', 'plain'])
        ->and(RuleSetBuilder::for(operationWithInput(content: ['application/json' => $schema, 'multipart/form-data' => $schema]), new RuleSetOptions)->closedKeys)
        ->toBe(['user.name', 'user_name', 'plain']);
});

// --- What a translated keyword leaves unenforced, as data ---

// The doctor reports these per operation, and it cannot read them out of the
// prose in `findings`: that list also carries what was merely worth saying (two
// media types over one schema, a stricter-than-the-contract note), which must
// never gate an exit code. So the keyword and the field are recorded beside the
// sentence, and only for the four ways a keyword the rule set reads comes out
// unenforced.
it('names the keyword and the field for each way a read keyword is left unenforced', function (
    array $content,
    array $query,
    array $expected,
): void {
    assert(array_is_list($query));

    $set = RuleSetBuilder::for(operationWithInput(content: $content, query: $query), new RuleSetOptions);

    expect($set->unenforced)->toBe($expected);
})->with([
    'a format no Laravel rule means the same as' => [
        ['application/json' => objectSchema(['website' => new Schema(types: [SchemaType::String], format: 'uri')])],
        [],
        ['format' => ['`website`']],
    ],
    'a format on a number, which nothing reads' => [
        ['application/json' => objectSchema(['price' => new Schema(types: [SchemaType::Number], format: 'float')])],
        [],
        ['format' => ['`price`']],
    ],
    'a format on a string that is not a mapped one' => [
        ['application/json' => objectSchema(['blob' => new Schema(types: [SchemaType::String], format: 'byte')])],
        [],
        ['format' => ['`blob`']],
    ],
    // A format meant for the other kind of number says nothing the type rule carries.
    'int32 on a number' => [
        ['application/json' => objectSchema(['count' => new Schema(types: [SchemaType::Number], format: 'int32')])],
        [],
        ['format' => ['`count`']],
    ],
    'int64 on a number' => [
        ['application/json' => objectSchema(['count' => new Schema(types: [SchemaType::Number], format: 'int64')])],
        [],
        ['format' => ['`count`']],
    ],
    // What the rules already carry, or what asserts nothing: handled, so nothing to report.
    'int64 on an integer, which the integer rule enforces' => [
        ['application/json' => objectSchema(['count' => new Schema(types: [SchemaType::Integer], format: 'int64')])],
        [],
        [],
    ],
    'int32 on an integer, which becomes its two bounds' => [
        ['application/json' => objectSchema(['count' => new Schema(types: [SchemaType::Integer], format: 'int32')])],
        [],
        [],
    ],
    'double on a number, which the numeric rule enforces' => [
        ['application/json' => objectSchema(['price' => new Schema(types: [SchemaType::Number], format: 'double')])],
        [],
        [],
    ],
    'password, an annotation' => [
        ['application/json' => objectSchema(['pwd' => new Schema(types: [SchemaType::String], format: 'password')])],
        [],
        [],
    ],
    // A field the rule set drops whole states constraints nothing enforces, and the doctor names each one.
    'a query parameter PHP appends to' => [
        [],
        [new QueryParameter('ids[]', new Schema(types: [SchemaType::Integer], minimum: 1.0, maximum: 100.0), required: true)],
        ['required' => ['`ids[]`'], 'type' => ['`ids[]`'], 'minimum' => ['`ids[]`'], 'maximum' => ['`ids[]`']],
    ],
    'a bracketed query parameter, now enforced' => [
        [],
        [new QueryParameter('page[size]', new Schema(types: [SchemaType::Integer], minimum: 1.0, maximum: 100.0), required: true)],
        [],
    ],
    'a query parameter whose name carries a star' => [
        [],
        [new QueryParameter('a*b', new Schema(types: [SchemaType::String], pattern: '^a'), required: true)],
        ['required' => ['`a*b`'], 'type' => ['`a*b`'], 'pattern' => ['`a*b`']],
    ],
    'a body property whose key carries a star' => [
        ['application/json' => objectSchema(['a*b' => new Schema(types: [SchemaType::String], maxLength: 3)], ['a*b'])],
        [],
        ['required' => ['`a*b`'], 'type' => ['`a*b`'], 'maxLength' => ['`a*b`']],
    ],
    'a nested body property whose key carries a star, and is not required' => [
        ['application/json' => objectSchema(['user' => objectSchema(['a*b' => new Schema(types: [SchemaType::Integer], minimum: 2.0)])])],
        [],
        ['type' => ['`user.a*b`'], 'minimum' => ['`user.a*b`']],
    ],
    'a required body key with no property, and a star' => [
        ['application/json' => objectSchema([], ['a*b'])],
        [],
        ['required' => ['`a*b`']],
    ],
    // `isFilePart` is no word of a contract, so it is named by the keyword the contract wrote: `format: binary`, or a
    // `contentMediaType` at 3.1.
    'a file part written as format: binary, in a JSON body' => [
        ['application/json' => objectSchema(['doc' => new Schema(types: [SchemaType::String], isFilePart: true)])],
        [],
        ['format' => ['`doc`']],
    ],
    'a file part written as contentMediaType, in a JSON body' => [
        ['application/json' => objectSchema(['doc' => new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: 'application/pdf')])],
        [],
        ['contentMediaType' => ['`doc`']],
    ],
    'int64 on a query parameter' => [
        [],
        [new QueryParameter('after', new Schema(types: [SchemaType::Integer], format: 'int64'))],
        [],
    ],
    'a pattern across the ECMA-262 / PCRE boundary' => [
        ['application/json' => objectSchema(['code' => new Schema(types: [SchemaType::String], pattern: '^\d+$')])],
        [],
        ['pattern' => ['`code`']],
    ],
    'a content media type no rule can match' => [
        ['multipart/form-data' => objectSchema(['doc' => new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: 'text/csv')])],
        [],
        ['contentMediaType' => ['`doc`']],
    ],
    'a keyword the walk reached no rule for, on the body itself' => [
        ['application/json' => new Schema(types: [SchemaType::Object], enum: [[]])],
        [],
        ['enum' => ['The body itself']],
    ],
    'a keyword on a query parameter' => [
        [],
        [new QueryParameter('sort', new Schema(types: [SchemaType::String], format: 'duration'))],
        ['format' => ['`sort`']],
    ],
    // OpenAPI 3.0: `required` on a `readOnly` property takes effect on the response only, so a request that
    // leaves it out does what the contract says. Its prose finding stays in the generated file, and the doctor
    // has nothing to report.
    'required on a readOnly property' => [
        ['application/json' => objectSchema(['id' => new Schema(types: [SchemaType::Integer], readOnly: true)], ['id'])],
        [],
        [],
    ],
]);

it('lists every field one keyword is unenforced on, once each, in the order they are met', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema([
        'website' => new Schema(types: [SchemaType::String], format: 'uri'),
        'tags' => new Schema(types: [SchemaType::Array], items: new Schema(types: [SchemaType::String], format: 'uri')),
        'age' => new Schema(types: [SchemaType::Integer], minimum: 1.0),
    ])]), new RuleSetOptions);

    expect($set->unenforced)->toBe(['format' => ['`website`', '`tags`[]']]);
});

// The sentence a reader opens the generated file for is not the data the doctor
// gates on. A body over two media types, and a closed body a form cannot close, are
// worth a line and neither is a keyword the contract wrote that nothing enforces.
it('records nothing for a finding that is information rather than an unenforced keyword', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: [
            'application/json' => objectSchema(['a' => new Schema(types: [SchemaType::String])]),
            'multipart/form-data' => objectSchema(['a' => new Schema(types: [SchemaType::String])]),
        ],
    ), new RuleSetOptions);

    expect($set->findings)->not->toBe([])
        ->and($set->unenforced)->toBe([]);
});

// A field the rule set drops whole (a `*` name, a name PHP delivers under no key or under another's, a `query` name no
// rule key can hold) is still a field the contract describes. The doctor names what it states the way it names it for a
// field the rule set keeps, and a field that states nothing loses nothing, so its finding is information.
it('records what a field the rule set drops states, as a kept field would', function (Operation $operation, array $expected): void {
    $set = RuleSetBuilder::for($operation, new RuleSetOptions);

    expect($set->unenforced)->toBe($expected)
        ->and($set->leavesUnenforced())->toBe($expected !== []);
})->with(function (): array {
    $form = 'application/x-www-form-urlencoded';
    $integer = new Schema(types: [SchemaType::Integer]);
    $string = new Schema(types: [SchemaType::String]);
    $both = static fn (Schema $schema): array => ['application/json' => $schema, $form => $schema];

    return [
        'a form name PHP delivers nowhere, integer and required' => [
            operationWithInput(content: [$form => objectSchema(['[x]' => $integer], ['[x]'])]),
            ['required' => ['`[x]`'], 'type' => ['`[x]`']],
        ],
        'a form name PHP delivers nowhere, stating nothing' => [
            operationWithInput(content: [$form => objectSchema(['[x]' => new Schema])], bodyRequired: false),
            [],
        ],
        'two form names PHP delivers as one' => [
            operationWithInput(content: [$form => objectSchema(['a.b' => $string, 'a_b' => $string])], bodyRequired: false),
            ['type' => ['`a.b`', '`a_b`']],
        ],
        'two form names PHP delivers as one, stating nothing' => [
            operationWithInput(content: [$form => objectSchema(['a.b' => new Schema, 'a_b' => new Schema])], bodyRequired: false),
            [],
        ],
        'a name PHP rewrites in a body that is JSON and a form, required' => [
            operationWithInput(content: $both(objectSchema(['a.b' => $string], ['a.b']))),
            ['required' => ['`a.b`'], 'type' => ['`a.b`']],
        ],
        'a name PHP rewrites in a body that is JSON and a form, stating nothing' => [
            operationWithInput(content: $both(objectSchema(['a.b' => new Schema])), bodyRequired: false),
            [],
        ],
        'an array and the name PHP delivers below it' => [
            operationWithInput(content: [$form => objectSchema([
                'page' => new Schema(types: [SchemaType::Array]),
                'page[size]' => $integer,
            ])], bodyRequired: false),
            ['type' => ['`page[size]`', '`page`']],
        ],
        // The rule set keeps the field and asks for more than the contract does, so it is recorded as stricter.
        'an optional object that requires a key, beside a name nested under it' => [
            operationWithInput(content: [$form => objectSchema([
                'x[b]' => new Schema(types: [SchemaType::Object], properties: ['d' => $integer], required: ['d']),
                'x[b][c]' => $integer,
            ])], bodyRequired: false),
            ['stricterRequired' => ['`x[b].d`']],
        ],
        'an object that makes a name required, beside a name nested under it' => [
            operationWithInput(content: [$form => new Schema(
                types: [SchemaType::Object],
                properties: ['x[b]' => new Schema(types: [SchemaType::Object]), 'x[b][c]' => $integer, 'y' => $integer],
                dependentRequired: ['x[b]' => ['y']],
            )], bodyRequired: false),
            ['stricterRequired' => ['`y`']],
        ],
        'a star name typed string' => [
            operationWithInput(content: ['application/json' => objectSchema(['a*b' => $string])]),
            ['type' => ['`a*b`']],
        ],
        'a star name that states nothing' => [
            operationWithInput(content: ['application/json' => objectSchema(['a*b' => new Schema])]),
            [],
        ],
        'a star name required and readOnly' => [
            operationWithInput(content: ['application/json' => objectSchema(['a*b' => new Schema(types: [SchemaType::String], readOnly: true)], ['a*b'])]),
            ['type' => ['`a*b`']],
        ],
        'a star name required in a PATCH body records no required' => [
            operationWithInput(method: 'patch', content: ['application/json' => objectSchema(['a*b' => $string], ['a*b'])]),
            ['type' => ['`a*b`']],
        ],
        'a star name required below the root of a PATCH body' => [
            operationWithInput(method: 'patch', content: ['application/json' => objectSchema([
                'user' => objectSchema(['a*b' => $string], ['a*b']),
            ])]),
            ['required' => ['`user.a*b`'], 'type' => ['`user.a*b`']],
        ],
        'a star name that is a recursion marker' => [
            operationWithInput(content: ['application/json' => objectSchema(['a*b' => Schema::recursion('#/components/schemas/Node', 'Node')])]),
            ['$ref' => ['`a*b`']],
        ],
        'a required name no property declares, with a star' => [
            operationWithInput(content: ['application/json' => objectSchema([], ['a*b'])]),
            ['required' => ['`a*b`']],
        ],
        'a query name PHP appends to' => [
            operationWithInput(method: 'get', query: [new QueryParameter('ids[]', $integer, required: true)]),
            ['required' => ['`ids[]`'], 'type' => ['`ids[]`']],
        ],
        'a query name PHP appends to, stating nothing' => [
            operationWithInput(method: 'get', query: [new QueryParameter('ids[]', new Schema)]),
            [],
        ],
        'two query names under one key, stating nothing' => [
            operationWithInput(method: 'get', query: [new QueryParameter('a.b', new Schema), new QueryParameter('a_b', new Schema)]),
            [],
        ],
        'two query names under one key, one of them typed' => [
            operationWithInput(method: 'get', query: [new QueryParameter('a.b', new Schema), new QueryParameter('a_b', $string)]),
            ['type' => ['`a_b`']],
        ],
        'a query name that is required, stating nothing else' => [
            operationWithInput(method: 'get', query: [new QueryParameter('ids[]', new Schema, required: true)]),
            ['required' => ['`ids[]`']],
        ],
    ];
});

// What the request never asks for of a field it keeps, it never asks for of one it drops: a `readOnly` property is a
// promise about responses, and a `PATCH` body is a partial update. A dropped name that only those make required has
// nothing left to report.
it('records no required for a dropped name nothing asks for', function (string $method, Schema $property): void {
    $set = RuleSetBuilder::for(operationWithInput(
        method: $method,
        content: ['application/json' => objectSchema(['a*b' => $property], ['a*b'])],
    ), new RuleSetOptions);

    expect($set->unenforced)->toBe([]);
})->with([
    'a readOnly name' => ['post', new Schema(readOnly: true)],
    'a top-level name of a PATCH body' => ['patch', new Schema],
]);

// A `readOnly` an `allOf` branch states counts as the property's own: the name is not asked for, so no `required` is
// recorded. What the dropped field states stays reported, and the `allOf` is one such keyword.
it('records no required for a dropped name whose readOnly comes from an allOf branch', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(
        content: ['application/json' => objectSchema(['a*b' => new Schema(allOf: [new Schema(readOnly: true)])], ['a*b'])],
    ), new RuleSetOptions);

    expect($set->unenforced)->toBe(['allOf' => ['`a*b`']]);
});

// A contract that builds when its field is kept or optional builds when the request drops the field: reading what a
// dropped field states is not the place to refuse its `allOf`. The refusal belongs to a field that gets rules.
it('builds a required field the rule set drops whose allOf contradicts itself', function (Operation $operation, array $expected): void {
    $set = RuleSetBuilder::for($operation, new RuleSetOptions);

    expect($set->unenforced)->toBe($expected);
})->with(function (): array {
    $form = 'application/x-www-form-urlencoded';
    $conflict = new Schema(types: [SchemaType::String], allOf: [new Schema(pattern: '^a'), new Schema(pattern: 'b$')]);

    return [
        'a star name' => [
            operationWithInput(content: ['application/json' => objectSchema(['a*b' => $conflict], ['a*b'])]),
            ['required' => ['`a*b`'], 'type' => ['`a*b`'], 'allOf' => ['`a*b`']],
        ],
        'a form name PHP delivers nowhere' => [
            operationWithInput(content: [$form => objectSchema(['[x]' => $conflict], ['[x]'])]),
            ['required' => ['`[x]`'], 'type' => ['`[x]`'], 'allOf' => ['`[x]`']],
        ],
    ];
});

// The JSON side of a name PHP rewrites keeps its rule, so there the refusal stays, as it always was.
it('still refuses a required field the rule set keeps whose allOf contradicts itself', function (string $name, array $media): void {
    $conflict = new Schema(types: [SchemaType::String], allOf: [new Schema(pattern: '^a'), new Schema(pattern: 'b$')]);

    expect(fn () => RuleSetBuilder::for(operationWithInput(
        content: array_fill_keys($media, objectSchema([$name => $conflict], [$name])),
    ), new RuleSetOptions))->toThrow(ConflictingInputException::class);
})->with([
    'a JSON name' => ['x', ['application/json']],
    'a name PHP rewrites, kept by its JSON rule' => ['a.b', ['application/json', 'application/x-www-form-urlencoded']],
]);

// A dropped trigger asks for its dependent only where a kept trigger would: a `readOnly` dependent is a promise about
// responses, and one the object already requires has the dependency on top of its own presence.
it('records dependentRequired on a dependent only where a kept trigger would ask for it', function (Operation $operation, array $expected): void {
    $set = RuleSetBuilder::for($operation, new RuleSetOptions);

    expect($set->unenforced)->toBe($expected)
        ->and($set->leavesUnenforced())->toBe($expected !== []);
})->with(function (): array {
    $form = 'application/x-www-form-urlencoded';
    $string = new Schema(types: [SchemaType::String]);
    $readOnly = new Schema(types: [SchemaType::String], readOnly: true);
    $json = static fn (array $properties, array $required, array $dependent): Operation => operationWithInput(content: [
        'application/json' => new Schema(types: [SchemaType::Object], properties: $properties, required: array_values($required), dependentRequired: $dependent),
    ]);
    $formBody = static fn (array $properties, array $required, array $dependent): Operation => operationWithInput(content: [
        $form => new Schema(types: [SchemaType::Object], properties: $properties, required: array_values($required), dependentRequired: $dependent),
    ], bodyRequired: false);

    return [
        'a star trigger, a plain dependent' => [
            $json(['email' => $string], [], ['a*b' => ['email']]),
            ['dependentRequired' => ['`email`']],
        ],
        'a star trigger, a readOnly dependent' => [
            $json(['email' => $readOnly], [], ['a*b' => ['email']]),
            [],
        ],
        'a star trigger, a dependent the object requires' => [
            $json(['email' => $string], ['email'], ['a*b' => ['email']]),
            [],
        ],
        'a form trigger PHP delivers nowhere, a readOnly dependent' => [
            $formBody(['[x]' => $string, 'email' => $readOnly], [], ['[x]' => ['email']]),
            ['type' => ['`[x]`']],
        ],
        'a form trigger PHP delivers nowhere, a dependent the object requires' => [
            $formBody(['[x]' => $string, 'email' => $string], ['email'], ['[x]' => ['email']]),
            ['required' => ['`email`'], 'type' => ['`[x]`']],
        ],
        'a form trigger PHP delivers nowhere, a plain dependent' => [
            $formBody(['[x]' => $string, 'email' => $string], [], ['[x]' => ['email']]),
            ['type' => ['`[x]`'], 'dependentRequired' => ['`email`']],
        ],
        'a kept trigger, a plain star dependent' => [
            $json(['a' => $string, 'b*' => $string], [], ['a' => ['b*']]),
            ['dependentRequired' => ['`b*`'], 'type' => ['`b*`']],
        ],
        'a kept trigger, a readOnly star dependent' => [
            $json(['a' => $string, 'b*' => $readOnly], [], ['a' => ['b*']]),
            ['type' => ['`b*`']],
        ],
        'a kept trigger, a star dependent the object requires' => [
            $json(['a' => $string, 'b*' => $string], ['b*'], ['a' => ['b*']]),
            ['required' => ['`b*`'], 'type' => ['`b*`']],
        ],
        'a kept trigger, a form dependent PHP delivers nowhere' => [
            $formBody(['a' => $string, '[x]' => $readOnly], [], ['a' => ['[x]']]),
            ['type' => ['`[x]`']],
        ],
    ];
});

// A name only a `dependentRequired` value names is walked when its own trigger has a rule, and not before: its `*`
// sentence is written once either way, by the walk of the names or by the trigger that has no rule.
it('writes the star sentence of a name only a dependentRequired value names once', function (array $properties, array $dependent): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => new Schema(
        types: [SchemaType::Object],
        properties: $properties,
        dependentRequired: $dependent,
    )]), new RuleSetOptions);

    expect(substr_count(implode("\n", $set->findings), '`b*` carries a `*`'))->toBe(1);
})->with([
    'a trigger no rule holds' => [[], ['a*' => ['b*'], 'b*' => ['c']]],
    'a trigger a rule holds' => [['a' => new Schema(types: [SchemaType::String])], ['a' => ['b*'], 'b*' => ['c']]],
]);

// The sentence of a dropped field that states nothing is information: it says what a reader of the file would not
// otherwise see, and counts for neither the build nor the doctor.
it('writes the finding of a field the rule set drops that states nothing as information', function (Operation $operation, string $finding): void {
    $set = RuleSetBuilder::for($operation, new RuleSetOptions);
    $named = array_values(array_filter($set->findings, static fn (string $line): bool => str_contains($line, $finding)));

    expect($named)->toHaveCount(1)
        ->and(array_values(array_intersect($named, $set->information)))->toBe($named)
        ->and($set->unenforced)->toBe([])
        ->and($set->leavesUnenforced())->toBeFalse();
})->with([
    'a form name PHP delivers nowhere' => [
        operationWithInput(content: ['application/x-www-form-urlencoded' => objectSchema(['[x]' => new Schema])], bodyRequired: false),
        '`[x]` is a property of a form body that PHP delivers under no name',
    ],
    'a star name' => [
        operationWithInput(content: ['application/json' => objectSchema(['a*b' => new Schema])]),
        '`a*b` carries a `*`',
    ],
    'a query name PHP appends to' => [
        operationWithInput(method: 'get', query: [new QueryParameter('ids[]', new Schema)]),
        '`ids[]` is a `query` parameter whose name PHP appends to',
    ],
]);

// A trigger that has no rule loses what it asked for: the dependent is never asked for through it. The doctor names the
// dependency on the dependent, and the one sentence that says it is not repeated by the sentence about the name.
it('records the dependentRequired a dropped trigger no longer asks for', function (Operation $operation, array $expected, string $trigger): void {
    $set = RuleSetBuilder::for($operation, new RuleSetOptions);

    expect($set->unenforced)->toBe($expected)
        ->and(substr_count(implode("\n", $set->findings), '`'.$trigger.'` would make `email` required'))->toBe(1)
        ->and(substr_count(implode("\n", $set->findings), 'carries a `*`'))->toBe(str_contains($trigger, '*') ? 1 : 0);
})->with(function (): array {
    $string = new Schema(types: [SchemaType::String]);

    return [
        'a star trigger that is also a property' => [
            operationWithInput(content: ['application/json' => new Schema(
                types: [SchemaType::Object],
                properties: ['a*b' => $string, 'email' => $string],
                dependentRequired: ['a*b' => ['email']],
            )]),
            ['dependentRequired' => ['`email`'], 'type' => ['`a*b`']],
            'a*b',
        ],
        'a star trigger no property declares' => [
            operationWithInput(content: ['application/json' => new Schema(
                types: [SchemaType::Object],
                properties: ['email' => $string],
                dependentRequired: ['a*b' => ['email']],
            )]),
            ['dependentRequired' => ['`email`']],
            'a*b',
        ],
        'a form name PHP delivers nowhere as the trigger' => [
            operationWithInput(content: ['application/x-www-form-urlencoded' => new Schema(
                types: [SchemaType::Object],
                properties: ['[x]' => $string, 'email' => $string],
                dependentRequired: ['[x]' => ['email']],
            )], bodyRequired: false),
            ['type' => ['`[x]`'], 'dependentRequired' => ['`email`']],
            '[x]',
        ],
    ];
});

// A key Laravel cannot name in a rule, and a type no single rule says, are constraints the contract writes that the
// request does not enforce: the doctor names each one, on the field it is written on.
it('records the keys and types no Laravel rule can hold', function (Operation $operation, array $expected): void {
    $set = RuleSetBuilder::for($operation, new RuleSetOptions);

    expect($set->unenforced)->toBe($expected)
        ->and($set->leavesUnenforced())->toBe($expected !== []);
})->with(function (): array {
    $form = 'application/x-www-form-urlencoded';
    $string = new Schema(types: [SchemaType::String]);
    $integer = new Schema(types: [SchemaType::Integer]);
    $json = static fn (Schema $schema, string $method = 'post'): Operation => operationWithInput(
        method: $method,
        content: ['application/json' => $schema],
    );
    $field = static fn (Schema $schema): Operation => $json(objectSchema(['field' => $schema]));
    $both = static fn (Schema $schema): Operation => operationWithInput(content: [
        'application/json' => $schema,
        $form => $schema,
    ]);
    $query = static fn (Schema $schema): Operation => operationWithInput(method: 'get', query: [new QueryParameter('mode', $schema)]);

    return [
        'a required name required_array_keys cannot hold' => [
            $json(objectSchema(['o' => objectSchema(['a.b' => $string], ['a.b'])])),
            ['required' => ['`o.a.b`']],
        ],
        'a closed object declaring a name with a dot' => [
            $json(objectSchema(['o' => new Schema(types: [SchemaType::Object], properties: ['a.b' => $string], additionalProperties: false)])),
            ['additionalProperties' => ['`o`']],
        ],
        'a closed form body accepting the key a rewritten name is delivered at' => [
            operationWithInput(content: [$form => new Schema(
                types: [SchemaType::Object],
                properties: ['user.name' => $string, 'plain' => $string],
                additionalProperties: false,
            )], bodyRequired: false),
            ['additionalProperties' => ['The body itself']],
        ],
        'more than one type' => [
            $field(new Schema(types: [SchemaType::String, SchemaType::Integer])),
            ['type' => ['`field`']],
        ],
        'type null alone' => [
            $field(new Schema(types: [SchemaType::Null])),
            ['type' => ['`field`']],
        ],
        'an untyped enum of integers' => [
            $field(new Schema(enum: [1, 2, 3])),
            ['enum' => ['`field`']],
        ],
        'an untyped boolean enum' => [
            $field(new Schema(enum: [true])),
            ['enum' => ['`field`']],
        ],
        'an untyped const' => [
            $field(new Schema(enum: [5])),
            ['enum' => ['`field`']],
        ],
        'an untyped enum through allOf' => [
            $field(new Schema(allOf: [new Schema(enum: [1, 2, 3])])),
            ['enum' => ['`field`']],
        ],
        'an untyped field writing oneOf' => [
            $field(new Schema(ignored: ['oneOf' => '#/paths/~1things/post/requestBody'])),
            ['oneOf' => ['`field`']],
        ],
        'an untyped field writing oneOf in an allOf branch' => [
            $field(new Schema(allOf: [new Schema(ignored: ['oneOf' => '#/paths/~1things/post/requestBody'])])),
            ['oneOf' => ['`field`']],
        ],
        'an untyped enum of booleans in a query' => [
            $query(new Schema(enum: [true])),
            ['enum' => ['`mode`']],
        ],
        'an untyped enum of integers beside a oneOf in a query' => [
            $query(new Schema(enum: [1, 2], ignored: ['oneOf' => '#/paths/~1things/get'])),
            ['enum' => ['`mode`'], 'oneOf' => ['`mode`']],
        ],
        'an integer of a body that is JSON and a form' => [
            $both(objectSchema(['field' => $integer])),
            ['type' => ['`field`']],
        ],
        'a number of a body that is JSON and a form' => [
            $both(objectSchema(['field' => new Schema(types: [SchemaType::Number])])),
            ['type' => ['`field`']],
        ],
        'a boolean of a body that is JSON and a form' => [
            $both(objectSchema(['field' => new Schema(types: [SchemaType::Boolean])])),
            ['type' => ['`field`']],
        ],
        'a name judged by shape in a body that is JSON and a form' => [
            $both(objectSchema(['page' => $integer, 'page[size]' => $integer])),
            ['type' => ['`page[size]`', '`page`']],
        ],
        'a recursion no named schema holds' => [
            $json(objectSchema(['child' => Schema::recursion('#/components/schemas/Node', 'Node')])),
            ['$ref' => ['`child`']],
        ],
        // The controls: what the request holds, or what the contract says nothing about.
        'an integer of a JSON body' => [$field($integer), []],
        'a nullable string' => [$field(new Schema(types: [SchemaType::String, SchemaType::Null])), []],
        'an untyped field' => [$field(new Schema), []],
        'an untyped field that is deprecated' => [$field(new Schema(ignored: ['deprecated' => '#/paths/~1things/post/requestBody'])), []],
        'an untyped enum of strings' => [$field(new Schema(enum: ['a', 'b'])), []],
    ];
});

// A name the walk writes under two sentences is still one entry per keyword and label.
it('names the oneOf of an untyped field once, whichever way the request reads it', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema([
        'field' => new Schema(
            allOf: [new Schema(ignored: ['oneOf' => '#/a'])],
            ignored: ['oneOf' => '#/b'],
        ),
    ])]), new RuleSetOptions);

    expect($set->unenforced)->toBe(['oneOf' => ['`field`']]);
});

it('records nothing for a keyword that became a rule', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema([
        'email' => new Schema(types: [SchemaType::String], format: 'email', pattern: '^[a-z]+$', maxLength: 10),
    ])]), new RuleSetOptions);

    expect($set->unenforced)->toBe([]);
});

// A body or a query parameter the rule set reads only in part: a media type it does not read, a root that is not an
// object, a serialization it does not read whole, an array under `any`, and a bracketed property of a deepObject. The
// finding in the generated file says so, and the doctor names what the contract states about each, where the rule set
// holds nothing of it. The rows are written out by hand, in the order the walk meets them.
it('records a body or a query parameter no rule set reads whole', function (Operation $operation, array $expected, ?RuleSetOptions $options = null): void {
    $set = RuleSetBuilder::for($operation, $options ?? new RuleSetOptions);

    expect($set->unenforced)->toBe($expected)
        ->and($set->leavesUnenforced())->toBe($expected !== []);
})->with(function (): array {
    $form = 'application/x-www-form-urlencoded';
    $string = new Schema(types: [SchemaType::String]);
    $integer = new Schema(types: [SchemaType::Integer]);
    $root = 'The body itself';
    $query = static fn (QueryParameter ...$parameters): Operation => operationWithInput(method: 'get', query: array_values($parameters));
    $deepObject = static fn (Schema $schema): Operation => $query(new QueryParameter('filter', $schema, style: 'deepObject', explode: true));
    $ids = new Schema(types: [SchemaType::Array], items: $integer, minItems: 1, maxItems: 3, uniqueItems: true);
    $closed = static fn (array $properties, array $required = []): Schema => new Schema(
        types: [SchemaType::Object],
        properties: $properties,
        required: array_values($required),
        additionalProperties: false,
    );
    $any = new RuleSetOptions(DeepObjectArrays::Any);

    return [
        'an unread media type alone' => [
            operationWithInput(content: ['application/xml' => objectSchema(['a' => $string])]),
            ['content' => ['`application/xml`']],
        ],
        'an unread media type beside JSON' => [
            operationWithInput(content: ['application/json' => objectSchema(['a' => $string]), 'application/xml' => objectSchema(['a' => $string])]),
            ['content' => ['`application/xml`']],
        ],
        'a required array root with a bound' => [
            operationWithInput(content: ['application/json' => new Schema(types: [SchemaType::Array], items: $string, maxItems: 3)]),
            ['required' => [$root], 'type' => [$root], 'maxItems' => [$root], 'items' => [$root]],
        ],
        'an untyped root with a value schema, optional' => [
            operationWithInput(content: ['application/json' => new Schema(additionalPropertiesSchema: $integer)], bodyRequired: false),
            ['additionalProperties' => [$root]],
        ],
        'an optional string root' => [
            operationWithInput(content: ['application/json' => $string], bodyRequired: false),
            ['type' => [$root]],
        ],
        'a required form body with a required field' => [
            operationWithInput(content: [$form => objectSchema(['a' => $string], ['a'])]),
            [],
        ],
        'an optional form body requiring a name' => [
            operationWithInput(content: [$form => objectSchema(['a' => $string, 'b' => $string], ['a'])], bodyRequired: false),
            ['required' => ['`a`']],
        ],
        'an optional form body requiring two names' => [
            operationWithInput(content: [$form => objectSchema(['a' => $string, 'b' => $string], ['a', 'b'])], bodyRequired: false),
            ['required' => ['`a`', '`b`']],
        ],
        'a required form body whose required name is a star' => [
            operationWithInput(content: [$form => objectSchema(['*' => $string], ['*'])]),
            ['required' => ['`*`'], 'type' => ['`*`']],
        ],
        'an array sent as separate keys' => [
            $query(new QueryParameter('tags', new Schema(types: [SchemaType::Array], items: $string, maxItems: 3))),
            ['type' => ['`tags`'], 'maxItems' => ['`tags`'], 'items' => ['`tags`']],
        ],
        'an array sent as one string' => [
            $query(new QueryParameter('tags', new Schema(types: [SchemaType::Array], items: $string, maxItems: 3), style: 'form', explode: false)),
            ['type' => ['`tags`'], 'maxItems' => ['`tags`'], 'items' => ['`tags`']],
        ],
        'an array with a delimited style' => [
            $query(new QueryParameter('tags', new Schema(types: [SchemaType::Array], items: $string, maxItems: 3), style: 'pipeDelimited', explode: false)),
            ['type' => ['`tags`'], 'maxItems' => ['`tags`'], 'items' => ['`tags`']],
        ],
        'a required array, which keeps its presence' => [
            $query(new QueryParameter('tags', new Schema(types: [SchemaType::Array], items: $string), required: true)),
            ['type' => ['`tags`'], 'items' => ['`tags`']],
        ],
        'a required object sent as separate keys' => [
            $query(new QueryParameter('f', objectSchema(['a' => $integer]), required: true)),
            ['required' => ['`f`'], 'type' => ['`f`'], 'properties' => ['`f`']],
        ],
        'a required object sent as one string' => [
            $query(new QueryParameter('f', objectSchema(['a' => $integer]), required: true, style: 'form', explode: false)),
            ['type' => ['`f`'], 'properties' => ['`f`']],
        ],
        'a deepObject beside a name nested under its key' => [
            $query(
                new QueryParameter('page', objectSchema(['size' => $integer]), style: 'deepObject', explode: true),
                new QueryParameter('page[size]', $integer),
            ),
            ['type' => ['`page`'], 'properties' => ['`page`']],
        ],
        'a deepObject with an integer property' => [
            $deepObject(objectSchema(['n' => $integer])),
            [],
        ],
        'an array held under any, with its bounds' => [
            $deepObject(objectSchema(['ids' => $ids])),
            ['type' => ['`filter[ids]`'], 'items' => ['`filter[ids]`'], 'minItems' => ['`filter[ids]`'], 'maxItems' => ['`filter[ids]`'], 'uniqueItems' => ['`filter[ids]`']],
            $any,
        ],
        'an array held under any, with only its items' => [
            $deepObject(objectSchema(['ids' => new Schema(types: [SchemaType::Array], items: $integer)])),
            ['type' => ['`filter[ids]`'], 'items' => ['`filter[ids]`']],
            $any,
        ],
        'an array held under any, with uniqueItems false' => [
            $deepObject(objectSchema(['ids' => new Schema(types: [SchemaType::Array], items: $integer, uniqueItems: false)])),
            ['type' => ['`filter[ids]`'], 'items' => ['`filter[ids]`']],
            $any,
        ],
        'an array under brackets' => [
            $deepObject(objectSchema(['ids' => $ids])),
            [],
        ],
        'an array under comma' => [
            $deepObject(objectSchema(['ids' => $ids])),
            [],
            new RuleSetOptions(DeepObjectArrays::Comma),
        ],
        'a bracketed property of a closed deepObject' => [
            $deepObject($closed(['a[b]' => $integer])),
            ['additionalProperties' => ['`filter`'], 'type' => ['`filter[a[b]]`']],
        ],
        'an empty bracketed property of a closed deepObject' => [
            $deepObject($closed(['e[f]' => new Schema])),
            ['additionalProperties' => ['`filter`']],
        ],
        'a bracketed property of an open deepObject' => [
            $deepObject(objectSchema(['a[b]' => $integer])),
            ['type' => ['`filter[a[b]]`']],
        ],
        'a required bracketed name no property declares, in an open deepObject' => [
            $deepObject(objectSchema(['ok' => $string], ['c[d]'])),
            ['required' => ['`filter[c[d]]`']],
        ],
        'a required bracketed name no property declares, in a closed deepObject' => [
            $deepObject($closed(['ok' => $string], ['c[d]'])),
            ['additionalProperties' => ['`filter`'], 'required' => ['`filter[c[d]]`']],
        ],
        'two bracketed names of a closed deepObject' => [
            $deepObject($closed(['a[b]' => $integer], ['c[d]'])),
            ['additionalProperties' => ['`filter`'], 'type' => ['`filter[a[b]]`'], 'required' => ['`filter[c[d]]`']],
        ],
    ];
});

// A required form body whose only required name the rule set drops keeps the empty-form sentence, because no rule
// refuses an empty form, and still counts through the name's own entry.
it('keeps the empty-form sentence beside a required name the rule set drops', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: [
        'application/x-www-form-urlencoded' => objectSchema(['*' => new Schema(types: [SchemaType::String])], ['*']),
    ]), new RuleSetOptions);
    $sentences = array_values(array_filter($set->information, static fn (string $line): bool => str_contains($line, 'a form with a `Content-Type` and no field')));

    expect($sentences)->toHaveCount(1)
        ->and($set->unenforced)->toHaveKey('required')
        ->and($set->leavesUnenforced())->toBeTrue();
});

// The empty form of a required form body is how a form writes `{}`, and the sentence is information. Taken out when a
// required key refuses it, from the information as from the findings.
it('takes the empty-form sentence out of the information too when a required key refuses an empty form', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: [
        'application/x-www-form-urlencoded' => objectSchema(['a' => new Schema(types: [SchemaType::String])], ['a']),
    ]), new RuleSetOptions);

    expect(implode("\n", $set->findings))->not->toContain('a form with a `Content-Type` and no field')
        ->and(implode("\n", $set->information))->not->toContain('a form with a `Content-Type` and no field');
});

// A recursive schema is validated down to the depth it states with `x-max-depth`, and a
// payload deeper than that is refused. A level is one crossing of the recursion marker,
// the expected keys below are written out by hand rather than derived from the schema,
// and the cases are the ones the rule set could get wrong: the default, a stated depth,
// zero, a list, a recursive pair whose sides disagree, and an `allOf`.
//
// @see docs/guide/code-generation/request-validation.md — "A recursive schema is validated to a stated depth"

/**
 * `Address`, which holds one `Address` as `parent`, the way a component that refers to itself reaches the rule set.
 */
function recursiveAddress(?int $maxDepth = null, bool $parentRequired = false, bool $nullable = false): Schema
{
    return new Schema(
        name: 'Address',
        types: $nullable ? [SchemaType::Object, SchemaType::Null] : [SchemaType::Object],
        properties: [
            'city' => new Schema(types: [SchemaType::String]),
            'parent' => Schema::recursion('#/components/schemas/Address', 'Address'),
        ],
        required: $parentRequired ? ['parent'] : [],
        maxDepth: $maxDepth,
        source: '#/components/schemas/Address',
    );
}

it('validates a recursion down to the depth the schema states and refuses what is below', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => recursiveAddress(maxDepth: 2)]), new RuleSetOptions);

    expect($set->rules)->toBe([
        'city' => ['sometimes', 'string'],
        'parent' => ['sometimes', 'array'],
        'parent.city' => ['sometimes', 'string'],
        'parent.parent' => ['sometimes', 'array'],
        'parent.parent.city' => ['sometimes', 'string'],
        'parent.parent.parent' => ['missing'],
    ]);
});

it('reads three levels when the schema states no depth', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => recursiveAddress()]), new RuleSetOptions);

    expect(array_keys($set->rules))->toBe([
        'city',
        'parent',
        'parent.city',
        'parent.parent',
        'parent.parent.city',
        'parent.parent.parent',
        'parent.parent.parent.city',
        'parent.parent.parent.parent',
    ])->and($set->rules['parent.parent.parent'])->toBe(['sometimes', 'array'])
        ->and($set->rules['parent.parent.parent.parent'])->toBe(['missing']);
});

it('refuses the recursive field itself when the schema states a depth of zero', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => recursiveAddress(maxDepth: 0)]), new RuleSetOptions);

    expect($set->rules)->toBe([
        'city' => ['sometimes', 'string'],
        'parent' => ['missing'],
    ]);
});

// `missing` says the key is absent. A required field that cannot be null keeps the presence the contract asks of it
// beside `missing`, so a payload that reaches the cut is refused, where `missing` alone would have let it through
// looser than the contract. Below the root that presence is the parent's `required_array_keys`, which the unrolled
// level already carries (a child's own presence is `sometimes`, so a tree that stops earlier is unaffected), and an
// optional field carries `missing` alone.
it('keeps the presence a required recursive field asks for beside the cut', function (): void {
    $requiredAtOnce = RuleSetBuilder::for(operationWithInput(content: ['application/json' => recursiveAddress(
        maxDepth: 0,
        parentRequired: true,
    )]), new RuleSetOptions);
    $optionalAtOnce = RuleSetBuilder::for(operationWithInput(content: ['application/json' => recursiveAddress(
        maxDepth: 0,
    )]), new RuleSetOptions);
    $requiredBelow = RuleSetBuilder::for(operationWithInput(content: ['application/json' => recursiveAddress(
        maxDepth: 1,
        parentRequired: true,
    )]), new RuleSetOptions);

    expect($requiredAtOnce->rules['parent'])->toBe(['present', 'missing'])
        ->and($optionalAtOnce->rules['parent'])->toBe(['missing'])
        ->and($requiredBelow->rules['parent'])->toBe(['present', 'array', 'required_array_keys:parent'])
        ->and($requiredBelow->rules['parent.parent'])->toBe(['missing']);
});

// A schema that allows `null` allows it at the cut as well, and nothing else: no Laravel rule says "null or absent"
// (`missing` refuses `null`, `prohibited` lets `""` and `[]` through), so the field carries the package's own.
// What the contract asks of the key stays beside it: here the root allows `null` too, so the key is asked through its
// sibling and not with a plain `present`, which would refuse a `null` body.
it('lets a nullable recursive field be null at the cut and nothing else', function (): void {
    $optional = RuleSetBuilder::for(operationWithInput(content: ['application/json' => recursiveAddress(
        maxDepth: 1,
        nullable: true,
    )]), new RuleSetOptions);
    $required = RuleSetBuilder::for(operationWithInput(content: ['application/json' => recursiveAddress(
        maxDepth: 0,
        parentRequired: true,
        nullable: true,
    )]), new RuleSetOptions);

    expect($optional->rules['parent.parent'])->toEqual(['sometimes', new NullOrAbsent])
        ->and($required->rules['parent'])->toEqual(['present_with:city', new NullOrAbsent]);
});

it('reads the rule at a list element cut as the rule alone', function (): void {
    $node = new Schema(
        name: 'Node',
        types: [SchemaType::Object, SchemaType::Null],
        properties: [
            'children' => new Schema(
                types: [SchemaType::Array],
                items: Schema::recursion('#/components/schemas/Node', 'Node'),
            ),
        ],
        maxDepth: 1,
        source: '#/components/schemas/Node',
    );

    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $node]), new RuleSetOptions);

    expect($set->rules['children.*.children.*'])->toEqual([new NullOrAbsent]);
});

it('unrolls a recursion through a list element', function (): void {
    $node = new Schema(
        name: 'Node',
        types: [SchemaType::Object],
        properties: [
            'children' => new Schema(
                types: [SchemaType::Array],
                items: Schema::recursion('#/components/schemas/Node', 'Node'),
            ),
        ],
        maxDepth: 1,
        source: '#/components/schemas/Node',
    );

    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $node]), new RuleSetOptions);

    expect($set->rules)->toBe([
        'children' => ['sometimes', 'array', 'list'],
        'children.*' => ['array'],
        'children.*.children' => ['sometimes', 'array', 'list'],
        'children.*.children.*' => ['missing'],
    ]);
});

// The limit at a marker is the depth of the schema it points to, so the two sides of a
// pair never have to agree, and the same pair reached from either side reads each side's
// own limit.
it('reads the limit at a marker from the schema it points to', function (): void {
    $author = static fn (Schema $book): Schema => new Schema(
        name: 'Author',
        types: [SchemaType::Object],
        properties: ['books' => new Schema(types: [SchemaType::Array], items: $book)],
        maxDepth: 1,
        source: '#/components/schemas/Author',
    );
    $book = static fn (Schema $author): Schema => new Schema(
        name: 'Book',
        types: [SchemaType::Object],
        properties: ['author' => $author],
        maxDepth: 2,
        source: '#/components/schemas/Book',
    );
    $authorMarker = Schema::recursion('#/components/schemas/Author', 'Author');
    $bookMarker = Schema::recursion('#/components/schemas/Book', 'Book');

    $fromAuthor = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $author($book($authorMarker))]), new RuleSetOptions);
    $fromBook = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $book($author($bookMarker))]), new RuleSetOptions);

    expect(array_keys($fromAuthor->rules))->toBe([
        'books',
        'books.*',
        'books.*.author',
        'books.*.author.books',
        'books.*.author.books.*',
        'books.*.author.books.*.author',
    ])->and($fromAuthor->rules['books.*.author'])->toBe(['sometimes', 'array'])
        ->and($fromAuthor->rules['books.*.author.books.*.author'])->toBe(['missing'])
        ->and(array_keys($fromBook->rules))->toBe([
            'author',
            'author.books',
            'author.books.*',
            'author.books.*.author',
            'author.books.*.author.books',
            'author.books.*.author.books.*',
            'author.books.*.author.books.*.author',
            'author.books.*.author.books.*.author.books',
            'author.books.*.author.books.*.author.books.*',
        ])->and($fromBook->rules['author.books.*.author.books.*'])->toBe(['array'])
        ->and($fromBook->rules['author.books.*.author.books.*.author.books.*'])->toBe(['missing']);
});

// The merged schema is what a marker re-enters, and it carries the component's own depth.
it('takes the depth from the component and not from a branch of its allOf', function (): void {
    $base = new Schema(
        name: 'Base',
        types: [SchemaType::Object],
        properties: ['id' => new Schema(types: [SchemaType::Integer])],
        maxDepth: 9,
        source: '#/components/schemas/Base',
    );
    $node = new Schema(
        name: 'Node',
        allOf: [
            $base,
            new Schema(properties: ['next' => Schema::recursion('#/components/schemas/Node', 'Node')]),
        ],
        maxDepth: 1,
        source: '#/components/schemas/Node',
    );

    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $node]), new RuleSetOptions);

    expect(array_keys($set->rules))->toBe(['id', 'next', 'next.id', 'next.next'])
        ->and($set->rules['next.next'])->toBe(['missing']);
});

// The cut refuses something the contract allows, which the principle permits when the
// generated file says so, and names the lever.
it('says in one finding that a deeper payload is refused and names x-max-depth as the lever', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => recursiveAddress(maxDepth: 2)]), new RuleSetOptions);
    $findings = array_values(array_filter($set->findings, static fn (string $finding): bool => str_contains($finding, '`x-max-depth`')));

    expect($findings)->toHaveCount(1)
        ->and($findings[0])
        ->toContain('`Address`')
        ->toContain('`x-max-depth: 2`')
        ->toContain('`parent.parent.parent`')
        ->toContain('`missing`')
        ->toContain('absent')
        ->toContain('`null` passes only where the schema is nullable')
        ->toContain('422');
});

// The three findings that say the request is stricter than the contract: each is in `findings` and in `stricter`, so the
// build does not count it as a constraint left unenforced, and none leaves one unenforced. "Nothing below it is validated" is looser: it is no stricter finding, and it
// does leave one unenforced.
it('names the findings that say the request is stricter than the contract', function (RuleSet $set, bool $leavesUnenforced): void {
    expect($set->findings)->not->toBe([])
        ->and($set->stricter === [])->toBe($leavesUnenforced)
        ->and(array_diff($set->stricter, $set->findings))->toBe([])
        ->and($set->leavesUnenforced())->toBe($leavesUnenforced);
})->with(function (): array {
    $png = new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: 'image/png');
    $stricter = static fn (array $content): RuleSet => RuleSetBuilder::for(operationWithInput(content: $content), new RuleSetOptions);

    return [
        'the untyped root' => [
            $stricter(['application/json' => new Schema(properties: ['name' => new Schema(types: [SchemaType::String])])]),
            false,
        ],
        'a depth cut' => [$stricter(['application/json' => recursiveAddress(maxDepth: 2)]), false],
        // An optional body: a required form says, looser, that an empty one reads as absent.
        'mimetypes' => [RuleSetBuilder::for(operationWithInput(
            content: ['multipart/form-data' => objectSchema(['avatar' => $png])],
            bodyRequired: false,
        ), new RuleSetOptions), false],
        'nothing below it is validated' => [RuleSetBuilder::for(fixtureOperation('recursion-allof-two-markers.yaml', 'createThing'), new RuleSetOptions), true],
    ];
});

it('says the depth is the default when the schema states none', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => recursiveAddress()]), new RuleSetOptions);
    $finding = implode("\n", $set->findings);

    expect($finding)->toContain('states no `x-max-depth`')
        ->toContain('3 levels')
        ->toContain('`parent.parent.parent.parent`');
});

it('says nothing about a recursion it never had to cut', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => objectSchema([
        'address' => new Schema(types: [SchemaType::Object]),
    ])]), new RuleSetOptions);

    expect(implode('', $set->findings))->not->toContain('x-max-depth');
});

it('counts the fields it refuses once, in the finding, however many the recursion branches into', function (): void {
    $tree = new Schema(
        name: 'Tree',
        types: [SchemaType::Object],
        properties: [
            'left' => Schema::recursion('#/components/schemas/Tree', 'Tree'),
            'right' => Schema::recursion('#/components/schemas/Tree', 'Tree'),
        ],
        maxDepth: 2,
        source: '#/components/schemas/Tree',
    );

    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $tree]), new RuleSetOptions);
    $cut = array_keys(array_filter($set->rules, static fn (array $rules): bool => in_array('missing', $rules, true)));

    expect($cut)->toBe([
        'left.left.left',
        'left.left.right',
        'left.right.left',
        'left.right.right',
        'right.left.left',
        'right.left.right',
        'right.right.left',
        'right.right.right',
    ])->and(implode('', $set->findings))->toContain('`left.left.left` and 7 more');
});

// The doctor gates on keywords the contract wrote that nothing enforces. `x-max-depth` is read
// and acted on, and the cut is a rule: there is nothing for the doctor to name.
it('leaves the doctor nothing to report for a recursion it cut', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => recursiveAddress()]), new RuleSetOptions);

    expect($set->unenforced)->toBe([]);
});

// Nothing to unroll when the ancestor is not one the walk holds: it is written inline, so it
// has no name to be found by. Presence and a finding, as before.
it('keeps presence and a finding for a recursion through a schema it cannot name', function (): void {
    $inline = new Schema(
        types: [SchemaType::Object],
        properties: ['next' => Schema::recursion('#/paths/~1things/post/requestBody/content/application~1json/schema')],
    );

    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => $inline]), new RuleSetOptions);

    expect($set->rules)->toBe(['next' => ['sometimes']])
        ->and(implode('', $set->findings))->toContain('points back at');
});

// The same thing from a document, not from objects built to look like one: the marker the
// extractor cuts must name a position the schema it points to is found under, whether that
// schema is written in the document or in another file, and whichever version wrote the depth.
it('unrolls a recursion read from a document', function (string $fixture, array $keys): void {
    $operation = extractFixture($fixture)[0];

    expect(array_keys(RuleSetBuilder::for($operation, new RuleSetOptions)->rules))->toBe($keys);
})->with([
    'a schema in the document, no depth stated' => ['recursive-schema-in-body.yaml', [
        'name', 'children', 'children.*',
        'children.*.name', 'children.*.children', 'children.*.children.*',
        'children.*.children.*.name', 'children.*.children.*.children', 'children.*.children.*.children.*',
        'children.*.children.*.children.*.name', 'children.*.children.*.children.*.children',
        'children.*.children.*.children.*.children.*',
    ]],
    'a schema in another file' => ['external-recursion/main.yaml', [
        'name', 'children', 'children.*',
        'children.*.name', 'children.*.children', 'children.*.children.*',
        'children.*.children.*.name', 'children.*.children.*.children', 'children.*.children.*.children.*',
        'children.*.children.*.children.*.name', 'children.*.children.*.children.*.children',
        'children.*.children.*.children.*.children.*',
    ]],
    'a depth stated at 3.0' => ['max-depth-3.0.yaml', [
        'city', 'parent', 'parent.city', 'parent.parent', 'parent.parent.city', 'parent.parent.parent',
    ]],
    'a depth stated at 3.1' => ['max-depth-3.1.yaml', [
        'city', 'parent', 'parent.city', 'parent.parent', 'parent.parent.city', 'parent.parent.parent',
    ]],
]);

// An `allOf` around a recursion, read from a document at both versions. What the wrapper states belongs to its own
// level, and what is written beside a marker belongs to every level the marker is crossed at. The expected keys and
// rules are written out by hand from `recursion-allof-*.yaml`.

/**
 * The operation of a fixture with the given `operationId`.
 */
function fixtureOperation(string $fixture, string $operationId): Operation
{
    foreach (extractFixture($fixture) as $operation) {
        if ($operation->operationId === $operationId) {
            return $operation;
        }
    }

    throw new RuntimeException(sprintf('`%s` has no operation `%s`.', $fixture, $operationId));
}

it('keeps what a wrapper around a recursive component states at the wrapper level', function (string $fixture): void {
    $set = RuleSetBuilder::for(fixtureOperation($fixture, 'createCategory'), new RuleSetOptions);

    expect($set->rules['name'])->toBe(['present', 'string'])
        ->and($set->rules['children.*'])->toBe(['array'])
        ->and($set->rules['children.*.children.*'])->toBe(['array'])
        ->and($set->rules['children.*.children.*.children.*'])->toBe(['array'])
        ->and($set->rules['children.*.children.*.children.*.children.*'])->toBe(['missing'])
        ->and(count($set->rules))->toBe(16);
})->with([
    'OpenAPI 3.0' => ['recursion-allof-3.0.yaml'],
    'OpenAPI 3.1' => ['recursion-allof-3.1.yaml'],
]);

// A mixin is the common way a component inherits and contains itself. The site is the marker merged with a named schema,
// so it carries that schema's name and source, and what decides is the ancestor the walk holds. The rules are the ones
// the walk wrote before the DTO side asked the same question: `main` at the commit that merged the request side.
it('unrolls a recursion behind a mixin', function (): void {
    $set = RuleSetBuilder::for(fixtureOperation('recursion-mixin.yaml', 'createNode'), new RuleSetOptions);

    expect($set->rules)->toBe([
        'label' => ['sometimes', 'string'],
        'child' => ['sometimes', 'array'],
        'child.label' => ['sometimes', 'string'],
        'child.child' => ['sometimes', 'array'],
        'child.child.label' => ['sometimes', 'string'],
        'child.child.child' => ['missing'],
        'child.child.tag' => ['sometimes', 'string'],
        'child.tag' => ['sometimes', 'string'],
    ])->and(implode("\n", $set->findings))->not->toContain('points back at');
});

// One predicate for the request and the DTO, and it is the ancestor the walk holds that answers.
it('says a marker unrolls when the walk holds its ancestor and the site has no marker branch left', function (): void {
    $marker = Schema::recursion('#/components/schemas/Node', 'Node');
    $ancestor = new Schema(name: 'Node', source: '#/components/schemas/Node', types: [SchemaType::Object]);
    $twoMarkers = new Schema(
        name: 'Node',
        allOf: [Schema::recursion('#/components/schemas/Other', 'Other')],
        recursesTo: '#/components/schemas/Node',
    );
    // A named schema merged ahead of the marker gives the site its own name and source.
    $mixin = new Schema(name: 'Mixin', source: '#/components/schemas/Mixin', recursesTo: '#/components/schemas/Node');

    expect(RuleSetBuilder::unrolls($marker, $ancestor))->toBeTrue()
        ->and(RuleSetBuilder::unrolls($mixin, $ancestor))->toBeTrue()
        // An unnamed ancestor is not on the stack: an inline schema has no name to be found by.
        ->and(RuleSetBuilder::unrolls($marker, null))->toBeFalse()
        ->and(RuleSetBuilder::unrolls($twoMarkers, $ancestor))->toBeFalse()
        ->and(RuleSetBuilder::unrolls(new Schema(types: [SchemaType::Object]), $ancestor))->toBeFalse();
});

it('applies what is written beside a marker at every level the marker is crossed at', function (string $fixture): void {
    $set = RuleSetBuilder::for(fixtureOperation($fixture, 'createNode'), new RuleSetOptions);

    expect($set->rules)->toBe([
        'label' => ['sometimes', 'string'],
        'next' => ['sometimes', 'array', 'required_array_keys:label'],
        'next.label' => ['sometimes', 'string'],
        'next.next' => ['sometimes', 'array', 'required_array_keys:label'],
        'next.next.label' => ['sometimes', 'string'],
        'next.next.next' => ['missing'],
    ]);
})->with([
    'OpenAPI 3.0' => ['recursion-allof-3.0.yaml'],
    'OpenAPI 3.1' => ['recursion-allof-3.1.yaml'],
]);

it('unrolls a recursive component a named allOf includes', function (string $fixture): void {
    $set = RuleSetBuilder::for(fixtureOperation($fixture, 'createNamedCategory'), new RuleSetOptions);

    expect($set->rules['children.*'])->toBe(['array'])
        ->and($set->rules['children.*.children.*.children.*.children.*'])->toBe(['missing'])
        ->and(count($set->rules))->toBe(16)
        ->and(implode('', $set->findings))->not->toContain('points back at');
})->with([
    'OpenAPI 3.0' => ['recursion-allof-3.0.yaml'],
    'OpenAPI 3.1' => ['recursion-allof-3.1.yaml'],
]);

it('unrolls a recursive component wrapped on a field, and keeps the wrapper to the wrapped level', function (string $fixture): void {
    $set = RuleSetBuilder::for(fixtureOperation($fixture, 'createTree'), new RuleSetOptions);

    expect($set->rules['root'])->toBe(['sometimes', 'array', 'required_array_keys:extra'])
        ->and($set->rules['root.next'])->toBe(['sometimes', 'array'])
        ->and($set->rules['root.next.next.next'])->toBe(['sometimes', 'array'])
        ->and($set->rules['root.next.next.next.next'])->toBe(['missing']);
})->with([
    'OpenAPI 3.0' => ['recursion-allof-3.0.yaml'],
    'OpenAPI 3.1' => ['recursion-allof-3.1.yaml'],
]);

// A depth written in the component's own inline branch is the component's: the finding must not tell its author the
// schema states none, and the included component's own depth (9) must not be the one used.
it('reads an x-max-depth written in a component\'s own inline allOf branch', function (): void {
    $set = RuleSetBuilder::for(fixtureOperation('recursion-depth-in-allof-branch.yaml', 'createNode'), new RuleSetOptions);

    expect(array_keys($set->rules))->toBe(['id', 'next', 'next.id', 'next.next'])
        ->and($set->rules['next.next'])->toBe(['missing'])
        ->and(implode('', $set->findings))->toContain('`x-max-depth: 1`')
        ->and(implode('', $set->findings))->not->toContain('states no `x-max-depth`');
});

// The finding says what a payload below the depth gets: `null` passes only when the schema is nullable, and the
// count of levels agrees with its noun.
it('says null passes below the depth only when the schema is nullable', function (bool $nullable, string $says, string $notSays): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => recursiveAddress(
        maxDepth: 2,
        nullable: $nullable,
    )]), new RuleSetOptions);
    $finding = implode("\n", $set->findings);

    expect($finding)->toContain($says)
        ->and($finding)->not->toContain($notSays);
})->with([
    'a nullable schema' => [true, '`null` passes because `Address` is nullable', '`null` passes only'],
    'a schema that is not nullable' => [false, '`null` passes only where the schema is nullable, and `Address` is not', 'because `Address` is nullable'],
]);

// An empty list of the recursive schema carries nothing, and the cut is on its elements, so it passes: the finding says
// so for a list, and does not call `[]` a 422 where the cut is a list element.
it('says an empty list of the recursive schema passes at the cut', function (): void {
    $node = new Schema(
        name: 'Node',
        types: [SchemaType::Object],
        properties: [
            'children' => new Schema(
                types: [SchemaType::Array],
                items: Schema::recursion('#/components/schemas/Node', 'Node'),
            ),
        ],
        maxDepth: 1,
        source: '#/components/schemas/Node',
    );

    $finding = implode("\n", RuleSetBuilder::for(operationWithInput(content: ['application/json' => $node]), new RuleSetOptions)->findings);

    expect($finding)->toContain('An empty list of `Node` passes')
        ->and($finding)->not->toContain('`[]` answer 422');
});

it('says one level, not 1 levels', function (): void {
    $set = RuleSetBuilder::for(operationWithInput(content: ['application/json' => recursiveAddress(maxDepth: 1)]), new RuleSetOptions);
    $finding = implode("\n", $set->findings);

    expect($finding)->toContain('1 level deep')
        ->and($finding)->not->toContain('1 levels');
});

// A recursion that branches grows as `k` to the power of the depth, so a depth that reads as reasonable for a tree is
// more rules than a request should evaluate, and then more than a process holds. When the stated depth does not fit
// the ceiling, the depth is lowered evenly for the operation and every branch is cut at the same level.
//
// By hand, for `Tree` (`value`, `left`, `right`): an expansion at crossing `c` below an applied depth `N` writes its own
// key, `value`, and two markers, so `T(c) = 2 + 2 T(c + 1)` and `T(N) = 1` (the cut key), which is `3 * 2^(N - c) - 2`.
// The root's `left` and `right` are crossing 0, so the unrolled keys are `2 * T(0) = 6 * 2^N - 4`: 764 at N = 7, which
// fits 1,000, and 1,532 at N = 8, which does not. The rule set is those and the root's `value`: 765.
it('lowers the depth evenly until the rules fit the ceiling, and says so', function (): void {
    $set = RuleSetBuilder::for(fixtureOperation('recursion-binary-tree-deep.yaml', 'createTree'), new RuleSetOptions);
    $cut = array_keys(array_filter($set->rules, static fn (array $rules): bool => $rules === ['missing']));
    $findings = array_values(array_filter($set->findings, static fn (string $finding): bool => str_contains($finding, 'ceiling')));

    expect(count($set->rules))->toBe(765)
        ->and($set->rules[str_repeat('left.', 6).'left'])->toBe(['sometimes', 'array'])
        ->and($set->rules[str_repeat('left.', 7).'left'])->toBe(['missing'])
        ->and($set->rules[str_repeat('right.', 7).'right'])->toBe(['missing'])
        ->and($cut)->toHaveCount(2 ** 8)
        ->and($findings)->toHaveCount(1)
        ->and($findings[0])
        ->toContain('`Tree`')
        ->toContain('`x-max-depth: 20`')
        ->toContain('1000')
        ->toContain('7 levels deep')
        ->toContain('on every branch')
        ->toContain('`x-max-depth`');
});

it('leaves no branch with its presence rule alone once the depth is lowered', function (): void {
    $set = RuleSetBuilder::for(fixtureOperation('recursion-binary-tree-deep.yaml', 'createTree'), new RuleSetOptions);
    $presenceOnly = array_filter($set->rules, static fn (array $rules): bool => $rules === ['sometimes']);

    expect($presenceOnly)->toBe([])
        ->and(implode('', $set->findings))->not->toContain('presence rule');
});

// The depth is lowered for the operation, as one cap on every recursive schema: a schema whose own depth is under it
// keeps it, and says nothing about a ceiling.
it('lowers only the schemas that are deeper than the depth that fits', function (): void {
    $set = RuleSetBuilder::for(fixtureOperation('recursion-ceiling-two-schemas.yaml', 'createThing'), new RuleSetOptions);
    $about = static fn (string $schema): string => implode("\n", array_filter(
        $set->findings,
        static fn (string $finding): bool => str_starts_with($finding, '`'.$schema.'` recurses'),
    ));

    expect($set->rules['meta.up.up.up'])->toBe(['missing'])
        ->and(array_key_exists('meta.up.up.up.up', $set->rules))->toBeFalse()
        ->and($set->rules['tree.'.str_repeat('left.', 6).'left'])->toBe(['sometimes', 'array'])
        ->and($set->rules['tree.'.str_repeat('left.', 7).'left'])->toBe(['missing'])
        ->and($about('Meta'))->toContain('`x-max-depth: 2`')
        ->and($about('Meta'))->not->toContain('ceiling')
        ->and($about('Tree'))->toContain('ceiling');
});

// By hand, for `Tree` and `Chain` (`note`, `next`) stated at 20 in one operation. A chain applied at `N` writes two keys
// for each of its `N` expansions and one for the cut, `2 N + 1`, and the tree writes `6 * 2^N - 4`. At a shared cap of 7
// that is 764 + 15 = 779 keys, which fits 1,000, and at 8 it is 1,532 + 17, which does not. The two are tied on 8, so the
// one with the most keys, the tree, is lowered to 7: 764 + 17 = 781 fits, and the chain keeps 8. The four keys the
// two roots hold without recursing are not unrolled, so the rule set is 785.
it('lowers the heavier of two tied schemas first, and only as far as the rules need', function (): void {
    $set = RuleSetBuilder::for(fixtureOperation('recursion-ceiling-tie.yaml', 'createThing'), new RuleSetOptions);
    $about = static fn (string $schema): string => implode("\n", array_filter(
        $set->findings,
        static fn (string $finding): bool => str_starts_with($finding, '`'.$schema.'` recurses'),
    ));

    expect($set->rules['tree.'.str_repeat('left.', 6).'left'])->toBe(['sometimes', 'array'])
        ->and($set->rules['tree.'.str_repeat('left.', 7).'left'])->toBe(['missing'])
        ->and($set->rules['chain.'.str_repeat('next.', 7).'next'])->toBe(['sometimes', 'array'])
        ->and($set->rules['chain.'.str_repeat('next.', 8).'next'])->toBe(['missing'])
        ->and(count($set->rules))->toBe(4 + 764 + 17)
        ->and($about('Tree'))->toContain('`x-max-depth: 20`')->toContain('7 levels deep')
        ->and($about('Chain'))->toContain('`x-max-depth: 20`')->toContain('8 levels deep');
});

// The `and`, `or` and `not` filter of a search endpoint, with no depth stated. By hand: an expansion writes its own
// key, three scalars and `and` and `or`, then crosses three markers, so the root's 5 keys and three crossings of 105
// make 320, which is under the ceiling and so unrolled in full.
it('unrolls the default depth of a search filter in full, under the ceiling', function (): void {
    $set = RuleSetBuilder::for(fixtureOperation('recursion-filter.yaml', 'search'), new RuleSetOptions);

    expect(count($set->rules))->toBe(320)
        ->toBeLessThan(RuleSetBuilder::MAX_UNROLLED_KEYS)
        ->and(implode('', $set->findings))->not->toContain('ceiling');
});

// A field that two branches of an `allOf` write as a marker to two different components is one field that has to
// satisfy both, and a rule set that unrolled one of them would silently drop the other. It keeps the presence rule it
// always had and the finding that nothing below it is validated, naming both.
it('keeps presence and a finding for a field that two allOf branches point back from', function (): void {
    $set = RuleSetBuilder::for(fixtureOperation('recursion-allof-two-markers.yaml', 'createThing'), new RuleSetOptions);

    expect($set->rules)->toEqual([
        'part' => ['sometimes'],
        'a' => ['sometimes', 'string'],
        'b' => ['sometimes', new WholeNumber, 'numeric'],
    ])->and(implode("\n", $set->findings))
        ->toContain('`part` points back at `#/components/schemas/Left` and `#/components/schemas/Right`')
        ->toContain('nothing below it is validated');
});

// The build and the doctor read one record. A request counts in the build warning exactly when its rule set holds a gap
// with an entry the doctor reports (or a document fault), and the findings left once one occurrence of each stricter,
// information and fault sentence is taken out say the same thing: a finding with no entry and no kind is a request the
// build counts and the doctor cannot name.
it('counts a request in the build warning exactly when the doctor reports a gap', function (Operation $operation, bool $gap, ?RuleSetOptions $options = null): void {
    $set = RuleSetBuilder::for($operation, $options ?? new RuleSetOptions);
    $left = $set->findings;

    // One occurrence per entry, not every finding with that text: a gap and a piece of information can read the same.
    foreach ([...$set->stricter, ...$set->information, ...$set->documentFaults] as $sentence) {
        $at = array_search($sentence, $left, true);

        if ($at !== false) {
            unset($left[$at]);
        }
    }

    expect($set->leavesUnenforced())->toBe($gap)
        ->and($left === [])->toBe($set->unenforced === []);
})->with(function (): array {
    $string = new Schema(types: [SchemaType::String]);
    $integer = new Schema(types: [SchemaType::Integer]);
    $boolean = new Schema(types: [SchemaType::Boolean]);
    $avatar = new Schema(types: [SchemaType::String], isFilePart: true, contentMediaType: 'image/png');
    $json = static fn (Schema $schema, string $method = 'post'): Operation => operationWithInput(method: $method, content: ['application/json' => $schema]);
    $deepObject = static fn (Schema $schema): Operation => operationWithInput(
        method: 'get',
        query: [new QueryParameter('filter', $schema, style: 'deepObject', explode: true)],
    );
    $required = static fn (Schema $schema): Operation => operationWithInput(
        method: 'get',
        query: [new QueryParameter('filter', $schema, required: true, style: 'deepObject', explode: true)],
    );
    $closed = static fn (array $properties, array $required = []): Schema => new Schema(
        types: [SchemaType::Object],
        properties: $properties,
        required: array_values($required),
        additionalProperties: false,
    );
    $ids = deepObjectArray($integer, min: 1, max: 3, unique: true);

    $rows = [
        // Gaps: a keyword or a type the request leaves unchecked, each with its entry.
        'an untyped enum stays a gap' => [$json(objectSchema(['level' => new Schema(enum: [1, 2, 3])])), true],
        'two media types with a file part' => [operationWithInput(
            content: [
                'application/json' => objectSchema(['avatar' => $avatar]),
                'multipart/form-data' => objectSchema(['avatar' => $avatar]),
            ],
        ), true],
        'an undeclared required name beside an unsparable value schema' => [$json(new Schema(
            types: [SchemaType::Object],
            properties: ['a.b' => $integer],
            required: ['c'],
            additionalPropertiesSchema: $integer,
        )), true],
        'a sentence that is information on another field' => [$json(objectSchema([
            'address.id' => new Schema,
            'address' => objectSchema(['id' => new Schema(enum: [1, 2])]),
        ])), true],
        'a reading line beside a gap' => [$deepObject(objectSchema([
            'ids' => deepObjectArray($integer),
            'next' => new Schema(types: [SchemaType::String], format: 'uri-reference'),
        ])), true],
        'an array held under any' => [$deepObject(objectSchema(['ids' => $ids])), true, new RuleSetOptions(DeepObjectArrays::Any)],
        'a bracketed property of a closed deepObject' => [$deepObject($closed(['a[b]' => $integer])), true],
        'an empty bracketed property of a closed deepObject' => [$deepObject($closed(['e[f]' => new Schema])), true],
        'an unread media type' => [operationWithInput(content: ['application/xml' => objectSchema(['a' => $string])]), true],
        'an unread media type beside JSON, with a required field' => [operationWithInput(content: [
            'application/json' => objectSchema(['a' => $string], ['a']),
            'application/xml' => objectSchema(['a' => $string], ['a']),
        ]), true],
        'a body that is not an object' => [$json($string), true],
        'a query array no rule set reads' => [operationWithInput(
            method: 'get',
            query: [new QueryParameter('tags', new Schema(types: [SchemaType::Array], items: $string), style: 'form', explode: false)],
        ), true],
        // Information and stricter: said in the generated file, and counted by neither the build nor the doctor.
        'a boolean item of a deepObject list' => [$deepObject(objectSchema(['flags' => deepObjectArray($boolean)])), false],
        'a dropped field that states nothing' => [operationWithInput(
            content: ['application/x-www-form-urlencoded' => objectSchema(['[x]' => new Schema])],
            bodyRequired: false,
        ), false],
        'an empty bracketed property of an open deepObject' => [$deepObject(objectSchema(['e[f]' => new Schema])), false],
        'a text boolean' => [operationWithInput(method: 'get', query: [new QueryParameter('notify', $boolean)]), false],
        'a PATCH' => [$json(objectSchema(['a' => $string], ['a']), 'patch'), false],
        'an empty form' => [operationWithInput(content: ['application/x-www-form-urlencoded' => objectSchema(['a' => $string])]), false],
        'a text enum' => [operationWithInput(method: 'get', query: [new QueryParameter('mode', new Schema(enum: [1, 2, 3]))]), false],
        'a required deepObject left out' => [$required(objectSchema(['a' => $integer])), false],
        'an empty list left out' => [$required(objectSchema(['ids' => deepObjectArray($integer)], ['ids'])), false],
        'a PUT' => [$json(objectSchema(['a' => $string, 'b' => $string], ['a']), 'put'), false],
        'a readOnly property that is required' => [$json(objectSchema(['id' => new Schema(types: [SchemaType::Integer], readOnly: true)], ['id'])), false],
        'the untyped root' => [$json(new Schema(properties: ['name' => $string])), false],
        'a depth cut' => [$json(recursiveAddress(maxDepth: 2)), false],
        // The body is no object, and it states nothing a request could leave unchecked: a field the rule set drops that
        // states nothing loses nothing, whether it is a name or the body itself.
        'an optional body that states nothing' => [operationWithInput(content: ['application/json' => new Schema], bodyRequired: false), false],
        'a required body that states nothing' => [operationWithInput(content: ['application/json' => new Schema]), true],
    ];

    // Every operation of the fixtures that hold a gap, and of those that hold a standard reading: each is a request
    // the build and the doctor must agree on.
    foreach ([['doctor-unreported-gaps.yaml', true], ['doctor-standard-readings.yaml', false], ['informational-findings.yaml', false]] as [$fixture, $gap]) {
        foreach (extractFixture($fixture) as $operation) {
            $rows[$fixture.' '.$operation->operationId] = [$operation, $gap];
        }
    }

    return $rows;
});
