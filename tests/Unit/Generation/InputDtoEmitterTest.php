<?php

declare(strict_types=1);

use Gcob\LaraSpecFirst\Contract\HttpMethod;
use Gcob\LaraSpecFirst\Contract\Operation;
use Gcob\LaraSpecFirst\Contract\PathTemplate;
use Gcob\LaraSpecFirst\Contract\RequestBody;
use Gcob\LaraSpecFirst\Contract\Schema;
use Gcob\LaraSpecFirst\Contract\SchemaType;
use Gcob\LaraSpecFirst\Generation\InputDtoEmitter;
use Gcob\LaraSpecFirst\Generation\InputDtoType;
use Gcob\LaraSpecFirst\Generation\PlannedInputDto;
use Symfony\Component\Process\Process;

/*
 * The text of a generated input DTO, asserted the way any other output is.
 *
 * Emitter-level, with the golden files beside it as the other half: they pin
 * every row of the type table at once, and they are real classes, so Pint and
 * Larastan judge them on every run. The `list<T>` and literal docblocks in them
 * are claims Larastan checks against the code under them, which is what keeps
 * those docblocks true.
 *
 * @see tests/Fixtures/Generated/Data
 * @see docs/guide/code-generation/dto-anatomy.md — "What each schema type becomes"
 */

/**
 * Every DTO the golden contract produces, keyed by class name.
 *
 * @return array<string, PlannedInputDto>
 */
function goldenDtos(): array
{
    $dtos = [];

    // The two contracts the golden files come from: the YAML one with the whole
    // type table, and the in-memory operation the golden request is built from.
    foreach ([extractFixture('input-dto-golden.yaml'), [goldenOperation()]] as $operations) {
        foreach (plannedRequests($operations)['plan']->dtos as $dto) {
            $dtos[$dto->shortName] = $dto;
        }
    }

    return $dtos;
}

function emittedDto(string $shortName, string $namespace = 'App\\Http\\Generated', string $specPath = 'openapi.yaml'): string
{
    return (new InputDtoEmitter($namespace, $specPath))->emit(goldenDtos()[$shortName])->contents;
}

it('emits a final readonly class that is Arrayable and JsonSerializable', function (): void {
    expect(emittedDto('NewUserInputDto'))
        ->toContain('namespace App\\Http\\Generated\\Data;')
        ->toContain('final readonly class NewUserInputDto implements Arrayable, JsonSerializable')
        ->toContain('use Illuminate\\Contracts\\Support\\Arrayable;')
        ->toContain('public static function from(array $payload): self')
        ->toContain('public function toArray(): array')
        ->toContain('public function jsonSerialize(): array');
});

it('imports Optional from this package explicitly', function (): void {
    expect(emittedDto('NewUserInputDto'))->toContain('use Gcob\\LaraSpecFirst\\Data\\Optional;');
});

it('imports nothing it does not use', function (): void {
    $emitted = emittedDto('AddressInputDto');

    expect($emitted)->not->toContain('CarbonImmutable')
        ->and($emitted)->not->toContain('UploadedFile');
});

// The table of dto-anatomy.md, row by row, on the request side.
it('declares each schema type as the table says', function (string $declaration): void {
    expect(emittedDto('NewUserInputDto'))->toContain($declaration);
})->with([
    'string' => ['public string $email,'],
    'optional integer' => ['public Optional|int $age,'],
    'optional number' => ['public Optional|float $score,'],
    'optional boolean' => ['public Optional|bool $active,'],
    'required nullable date' => ['public ?CarbonImmutable $born_on,'],
    'optional date-time' => ['public Optional|CarbonImmutable $seen_at,'],
    'enum as its scalar' => ['public Optional|string $status,'],
    'integer enum' => ['public Optional|int $level,'],
    'required nullable string' => ['public ?string $nickname,'],
    'a $ref object' => ['public AddressInputDto $address,'],
    'an inline object' => ['public Optional|NewUserProfileInputDto $profile,'],
    'a list' => ['public Optional|array $tags,'],
    'an object with no properties' => ['public Optional|array $meta,'],
    'a file part' => ['public Optional|UploadedFile $avatar,'],
    'no type at all' => ['public mixed $anything,'],
]);

it('writes an enumeration as a literal union in the docblock', function (): void {
    expect(emittedDto('NewUserInputDto'))->toContain("@param  Optional|'active'|'banned'  \$status")
        // Not a union for an integer enumeration, which is cast and so an `int`: its
        // values are said in words, for whoever opens the class.
        ->and(emittedDto('NewUserInputDto'))->not->toContain('1|2')
        ->and(emittedDto('NewUserInputDto'))->toContain('@param  Optional|int  $level  one of 1, 2');
});

it('writes a list as list<T> in the docblock', function (): void {
    expect(emittedDto('NewUserInputDto'))
        ->toContain('@param  Optional|list<string>  $tags')
        ->toContain('@param  Optional|list<int>  $ids')
        ->toContain('@param  Optional|list<NewUserRolesItemInputDto>  $roles')
        ->toContain('@param  Optional|list<list<int>|null>  $matrix')
        ->toContain('@param  Optional|list<CarbonImmutable>  $visits')
        ->toContain('@param  Optional|array<array-key, mixed>  $meta');
});

it('casts the scalars the request side delivers as strings', function (): void {
    expect(emittedDto('NewUserInputDto'))
        ->toContain("age: array_key_exists('age', \$payload) ? (int) \$payload['age'] : new Optional,")
        ->toContain("score: array_key_exists('score', \$payload) ? (float) \$payload['score'] : new Optional,")
        ->toContain("active: array_key_exists('active', \$payload) ? filter_var(\$payload['active'], FILTER_VALIDATE_BOOL) : new Optional,");
});

// `CarbonImmutable::parse(null)` is the current time, so a nullable date is
// checked before anything converts it.
it('tests for null before converting a nullable value', function (): void {
    expect(emittedDto('NewUserInputDto'))
        ->toContain("born_on: \$payload['born_on'] === null ? null : CarbonImmutable::parse(\$payload['born_on']),")
        ->toContain("nickname: \$payload['nickname'],");
});

it('converts a list by what its elements are', function (): void {
    expect(emittedDto('NewUserInputDto'))
        ->toContain("array_values(array_map(intval(...), \$payload['ids']))")
        ->toContain("array_values(array_map(NewUserRolesItemInputDto::from(...), \$payload['roles']))")
        ->toContain("array_values(array_map(static fn (mixed \$item): CarbonImmutable => CarbonImmutable::parse(\$item)->setTimezone(date_default_timezone_get()), \$payload['visits']))")
        ->toContain('array_values(array_map(static fn (mixed $item): ?array => $item === null ? null : array_values(array_map(intval(...), $item)), $payload[\'matrix\']))')
        // Strings go in as they are, and so do files.
        ->toContain("tags: array_key_exists('tags', \$payload) ? \$payload['tags'] : new Optional,");
});

// Why: Eloquent's `datetime` cast keeps the clock digits of a value and drops its offset, so a request `date-time` that
// kept the client's offset was stored hours off. `from()` sets it to the app timezone, at every depth, and a `date` is
// a calendar day, which has no timezone to set (card #241, ADR 0025).
it('sets a request date-time to the app timezone when it is built', function (): void {
    $seenAt = "seen_at: array_key_exists('seen_at', \$payload) ? CarbonImmutable::parse(\$payload['seen_at'])->setTimezone(date_default_timezone_get()) : new Optional,";

    expect(emittedDto('NewUserInputDto'))
        ->toContain($seenAt)
        ->toContain("array_values(array_map(static fn (mixed \$item): CarbonImmutable => CarbonImmutable::parse(\$item)->setTimezone(date_default_timezone_get()), \$payload['visits']))")
        ->toContain("born_on: \$payload['born_on'] === null ? null : CarbonImmutable::parse(\$payload['born_on']),")
        ->and(emittedDto('NewUserPartialInputDto'))->toContain($seenAt);
    expect(emittedDto('NewUserInputDto'))->not->toContain("CarbonImmutable::parse(\$payload['born_on'])->setTimezone");
});

it('writes the contract\'s keys back out', function (): void {
    expect(emittedDto('NewUserInputDto'))
        ->toContain("'born_on' => \$this->born_on?->toDateString(),")
        ->toContain("\$array['seen_at'] = \$this->seen_at->format('Y-m-d\\TH:i:s.uP');")
        ->toContain("'address' => \$this->address->toArray(),")
        ->toContain('array_map(static fn (NewUserRolesItemInputDto $item): array => $item->toArray(), $this->roles)')
        ->toContain("array_map(static fn (CarbonImmutable \$item): string => \$item->format('Y-m-d\\TH:i:s.uP'), \$this->visits)");
});

// The reason the type exists: an absent property must not be written back as a
// `null` over a stored column.
it('leaves an Optional out of toArray()', function (): void {
    expect(emittedDto('NewUserInputDto'))
        ->toContain('if (! $this->age instanceof Optional) {')
        ->toContain("\$array['age'] = \$this->age;");
});

// A key that is not an identifier gets a derived name, and the key as written
// stays in `from()` and `toArray()`.
it('derives a property name for a key that is not an identifier', function (): void {
    expect(emittedDto('NewUserInputDto'))
        ->toContain('public Optional|string $user_id,')
        ->toContain('public Optional|bool $_2fa,')
        ->toContain("user_id: array_key_exists('user-id', \$payload) ? \$payload['user-id'] : new Optional,")
        ->toContain("\$array['2fa'] = \$this->_2fa;")
        ->toContain('`user-id` is not a PHP identifier, so it is read into `$user_id`');
});

it('makes every property of the partial type optional', function (): void {
    expect(emittedDto('NewUserPartialInputDto'))
        ->toContain('public Optional|string $email,')
        ->toContain('public Optional|CarbonImmutable|null $born_on,')
        ->toContain('public Optional|AddressInputDto $address,')
        ->and(emittedDto('NewUserPartialInputDto'))
        // A nested object inside a `PATCH` stays complete.
        ->not->toContain('AddressPartialInputDto');
});

// The rules validate a recursion down to the depth the schema states and refuse what is below it, so
// the node is built from input that was checked: the class calls its own `from()`.
it('builds a recursive node with the class it points back at', function (): void {
    expect(emittedDto('AddressInputDto'))
        ->toContain('public Optional|AddressInputDto $parent,')
        ->toContain("parent: array_key_exists('parent', \$payload) ? AddressInputDto::from(\$payload['parent']) : new Optional,")
        ->toContain("\$array['parent'] = \$this->parent->toArray();");
    expect(emittedDto('AddressInputDto'))
        ->not->toContain('mixed $parent', 'points back at');
});

it('carries the provenance of the schema it describes', function (): void {
    expect(emittedDto('NewUserInputDto', specPath: 'contracts/api.yaml'))
        ->toContain('contracts/api.yaml')
        ->toContain('#/components/schemas/NewUser')
        ->toContain('Class name taken from the schema `NewUser`')
        ->toContain('Read by `post /users`.');
});

it('points at the request whose dto() builds it', function (): void {
    expect(emittedDto('NewUserInputDto'))
        ->toContain('@see `\\App\\Http\\Generated\\Requests\\CreateUserRequest::dto()`')
        ->and(emittedDto('NewUserPartialInputDto'))
        ->toContain('@see `\\App\\Http\\Generated\\Requests\\UpdateUserRequest::dto()`');
});

it('says where an inline schema is written and how it got its name', function (): void {
    expect(emittedDto('NewUserProfileInputDto'))
        ->toContain('#/components/schemas/NewUser/properties/profile')
        ->toContain('Class name derived from its parent\'s name and the property `profile`');
});

it('says so when no operation reads a type directly', function (): void {
    expect(emittedDto('AddressInputDto'))
        ->toContain('No operation reads this type directly: it is the type of a property of another DTO');
});

// The partial type is generated for every body, so one that nothing reads says so
// rather than looking like dead code.
it('says so when no operation reads the partial type', function (): void {
    $dtos = goldenDtos();

    expect(emittedDto('CreateUserPartialInputDto'))->toContain('No operation reads this type. It is generated beside the full one for every body')
        ->and($dtos['NewUserPartialInputDto']->readers)->toBe(['patch /users/{id}'])
        ->and($dtos['NewUserInputDto']->readers)->toBe(['post /users']);
});

// A merge patch holds a nested object outside a list as a partial type that no operation reads directly, so the file
// says who asks for it and does not claim a reader it has not got.
it('says why a nested object of a merge patch has a partial type', function (): void {
    $text = static fn (string $name): string => preg_replace('/\s*\n\s*\*\s*/', ' ', emittedDto($name)) ?? '';
    $nested = $text('AddressPartialInputDto');
    $root = $text('UpdateHomePartialInputDto');

    expect($nested)->toContain('The partial type: every property is `Optional`, and `toArray()` leaves out the ones the client did not send. - The JSON merge patch')
        ->and($nested)->toContain('The JSON merge patch (RFC 7396) of `patch /users/{id}/home` holds it as a nested object')
        ->and($nested)->toContain('No operation reads this type directly: it is the type of a property of another DTO.')
        ->and($nested)->not->toContain('generated beside the full one for every body')
        ->and($nested)->not->toContain('absent entirely')
        ->and($nested)->not->toContain('reads it, so')
        ->and($root)->toContain('A partial update reads it, and so does a body that may be absent entirely.')
        ->and($root)->toContain('A JSON merge patch (RFC 7396) reads it, so an object it holds outside a list is a partial type too')
        ->and($root)->toContain('Read by `patch /users/{id}/home`.')
        ->and($root)->not->toContain('holds it as a nested object');
});

it('leaves no trailing whitespace in what it writes', function (): void {
    foreach (array_keys(goldenDtos()) as $name) {
        foreach (explode("\n", emittedDto($name)) as $line) {
            expect($line)->toBe(rtrim($line));
        }
    }
});

/**
 * The DTOs the golden files pin, which are every one the contract produces.
 */
dataset('golden dtos', [
    'NewUserInputDto',
    'NewUserPartialInputDto',
    'AddressInputDto',
    'NewUserProfileInputDto',
    'NewUserRolesItemInputDto',
    'CreateUserInputDto',
    'CreateUserPartialInputDto',
    'CreateUserAddressInputDto',
    'UpdateHomeInputDto',
    'UpdateHomePartialInputDto',
    'AddressPartialInputDto',
    'UpdateHomeRoomsItemInputDto',
]);

it('reproduces the golden file byte for byte', function (string $name): void {
    $emitted = emittedDto(
        $name,
        namespace: 'Gcob\\LaraSpecFirst\\Tests\\Fixtures\\Generated',
        specPath: str_starts_with($name, 'CreateUser') ? 'tests/Fixtures/golden.yaml' : 'tests/Fixtures/input-dto-golden.yaml',
    );

    expect($emitted)->toBe(file_get_contents(dirname(__DIR__, 2).'/Fixtures/Generated/Data/'.$name.'.php'));
})->with('golden dtos');

it('has a golden file for every DTO the contract produces', function (): void {
    $files = array_map(
        static fn (string $path): string => basename($path, '.php'),
        glob(dirname(__DIR__, 2).'/Fixtures/Generated/Data/*.php') ?: [],
    );
    sort($files);
    $produced = array_keys(goldenDtos());
    sort($produced);

    expect($files)->toBe($produced);
});

// The build and a consumer's formatter rewrite each other forever if the emitted
// bytes are not already formatted. Asserted against the real formatter, on the
// golden files the test above pins as the emitter's own output.
it('emits bytes Pint has nothing to change in', function (): void {
    $pint = new Process(
        [PHP_BINARY, 'vendor/bin/pint', '--test', dirname(__DIR__, 2).'/Fixtures/Generated/Data'],
        dirname(__DIR__, 3),
    );

    $pint->run();

    expect($pint->getExitCode())->toBe(0, $pint->getOutput().$pint->getErrorOutput());
});

// An enumeration value is data from the specification and a docblock is code: a
// string holding the sequence that closes a comment would end the docblock and
// turn what follows into statements, and the file would load and run it.
it('never writes an enumeration value that could close a docblock', function (string $value): void {
    $operation = new Operation(
        index: 0,
        method: HttpMethod::Post,
        path: PathTemplate::fromString('/things'),
        operationId: 'createThing',
        requestBody: new RequestBody(['application/json' => new Schema(
            types: [SchemaType::Object],
            properties: ['kind' => new Schema(types: [SchemaType::String], enum: ['safe', $value])],
        )], true),
    );
    $plan = plannedRequests([$operation])['plan'];
    $emitted = (new InputDtoEmitter('App\\Http\\Generated', 'openapi.yaml'))->emit($plan->dtos[0])->contents;

    expect($emitted)->not->toContain('__destruct')
        ->and($emitted)->toContain('public Optional|string $kind,');

    $file = tempnam(sys_get_temp_dir(), 'dto');
    file_put_contents($file, $emitted);
    exec('php -l '.escapeshellarg($file).' 2>&1', $output, $status);
    unlink($file);

    expect($status)->toBe(0);
})->with([
    'a comment terminator' => ["*/ public function __destruct() { echo 'x'; } /*"],
    'a newline' => ["a\n * @var __destruct"],
]);

it('keeps the literal union for an enumeration that is safe to write', function (): void {
    expect(emittedDto('NewUserInputDto'))->toContain("'active'|'banned'");
});

// A list of booleans converts each element, and `boolval(...)` read "false" as true.
it('converts a list of booleans element by element with the text-aware cast', function (): void {
    $type = new InputDtoType(InputDtoType::LIST, item: new InputDtoType(InputDtoType::BOOL));

    $expression = $type->from('$flags');
    $flags = ['false', 'true', '0', '1'];

    expect($expression)->toContain('filter_var($item, FILTER_VALIDATE_BOOL)')
        ->and($expression)->not->toContain('boolval')
        ->and(eval('return '.$expression.';'))->toBe([false, true, false, true]);
});

/**
 * The input DTO the emitter writes for the body of `map-bodies.yaml`, whose properties are maps.
 */
function emittedMapBody(): string
{
    $dtos = array_column(plannedRequests(extractFixture('map-bodies.yaml'))['plan']->dtos, null, 'shortName');

    return (new InputDtoEmitter('App\\Http\\Generated', 'openapi.yaml'))->emit($dtos['CreateThingInputDto'])->contents;
}

// A map keeps its keys, since they are the data, so no `array_values()` where a list has one. Each value converts as
// an element of a list does, and a value with nothing to convert goes in and out as it is.
it('writes the conversion of each value of a map property both ways', function (): void {
    expect(emittedMapBody())
        ->toContain('@param  Optional|array<array-key, int>  $counts')
        ->toContain("counts: array_key_exists('counts', \$payload) ? array_map(intval(...), \$payload['counts']) : new Optional,")
        ->toContain('@param  Optional|array<array-key, PetInputDto>  $pets')
        ->toContain("array_map(PetInputDto::from(...), \$payload['pets'])")
        ->toContain('array_map(static fn (PetInputDto $item): array => $item->toArray(), $this->pets)')
        ->toContain('@param  Optional|array<array-key, CarbonImmutable>  $seen')
        ->toContain("array_map(static fn (mixed \$item): CarbonImmutable => CarbonImmutable::parse(\$item)->setTimezone(date_default_timezone_get()), \$payload['seen'])")
        ->toContain("array_map(static fn (CarbonImmutable \$item): string => \$item->format('Y-m-d\\TH:i:s.uP'), \$this->seen)")
        ->toContain('use Carbon\\CarbonImmutable;')
        ->toContain('@param  Optional|array<array-key, list<int>>  $scores')
        ->toContain("array_map(static fn (array \$item): array => array_values(array_map(intval(...), \$item)), \$payload['scores'])")
        ->toContain('@param  Optional|array<array-key, CreateThingLabelsValueInputDto>  $labels')
        ->toContain("array_map(CreateThingLabelsValueInputDto::from(...), \$payload['labels'])")
        // Nothing to convert: the value goes in as it is, and so does an open map.
        ->toContain("\$array['counts'] = \$this->counts;")
        ->toContain('@param  Optional|array<array-key, mixed>  $open')
        ->toContain("open: array_key_exists('open', \$payload) ? \$payload['open'] : new Optional,");
    expect(emittedMapBody())->not->toContain("array_values(array_map(intval(...), \$payload['counts']))");
    expect(emittedMapBody())->not->toContain('array_values(array_map(PetInputDto');
});

// The keys of a map body are the data: the property is the payload, not one key of it, so `from()` hands the whole
// payload over, `toArray()` returns the property, and the key type is `array-key` all the way through (PHP turns a
// numeric key into an `int`).
it('writes a map body whole, as the payload and back', function (): void {
    $dto = emittedMapOfDtos();

    expect($dto)
        ->toContain('@param  array<array-key, mixed>  $payload')
        ->toContain('@param  array<array-key, PetInputDto>  $additionalProperties')
        ->toContain('additionalProperties: array_map(PetInputDto::from(...), $payload),')
        ->toContain('return array_map(static fn (PetInputDto $item): array => $item->toArray(), $this->additionalProperties);')
        ->toContain('@implements Arrayable<array-key, mixed>');
    expect($dto)->not->toContain('Optional')
        ->and($dto)->not->toContain("\$payload['additionalProperties']");
});

/**
 * The input DTO the emitter writes for a body that is a map of `Pet`.
 */
function emittedMapOfDtos(): string
{
    $pet = new Schema(name: 'Pet', source: '#/components/schemas/Pet', types: [SchemaType::Object], properties: ['name' => new Schema(types: [SchemaType::String])]);
    $operation = new Operation(
        index: 0,
        method: HttpMethod::Put,
        path: PathTemplate::fromString('/labels'),
        operationId: 'replaceLabels',
        requestBody: new RequestBody(['application/json' => new Schema(types: [SchemaType::Object], additionalPropertiesSchema: $pet)], true),
    );
    $dtos = array_column(plannedRequests([$operation])['plan']->dtos, null, 'shortName');

    return (new InputDtoEmitter('App\\Http\\Generated', 'openapi.yaml'))->emit($dtos['ReplaceLabelsInputDto'])->contents;
}
