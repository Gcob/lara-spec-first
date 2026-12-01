<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Gcob\LaraSpecFirst\Data\Optional;
use Gcob\LaraSpecFirst\Generation\FormRequestEmitter;
use Gcob\LaraSpecFirst\Generation\InputDtoEmitter;
use Gcob\LaraSpecFirst\Tests\Fixtures\Generated\Data\AddressInputDto;
use Gcob\LaraSpecFirst\Tests\Fixtures\Generated\Data\NewUserInputDto;
use Gcob\LaraSpecFirst\Tests\Fixtures\Generated\Data\NewUserPartialInputDto;
use Gcob\LaraSpecFirst\Tests\Fixtures\Generated\Data\UpdateHomePartialInputDto;
use Gcob\LaraSpecFirst\Tests\Fixtures\Generated\Data\UpdateHomeRoomsItemInputDto;
use Gcob\LaraSpecFirst\Tests\Fixtures\Generated\Requests\UpdateUserRequest;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * A generated DTO, run.
 *
 * The emitter tests assert what the class says, and Larastan judges the golden
 * file's types. This is the third half: what the class does when a validated
 * payload goes through it, which is where a cast that reads right and converts
 * wrongly shows up. The classes are the committed golden files, so they are the
 * artefact rather than a copy of it.
 *
 * @see docs/guide/code-generation/dto-anatomy.md — "One class, three members"
 */

/**
 * What `validated()` hands a multipart body: every scalar a string.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function multipartPayload(array $overrides = []): array
{
    return [
        'email' => 'ada@example.test',
        'born_on' => null,
        'nickname' => null,
        'address' => ['street' => '1 Main St'],
        ...$overrides,
    ];
}

it('casts what a multipart body delivers as strings', function (): void {
    $dto = NewUserInputDto::from(multipartPayload([
        'age' => '42',
        'score' => '1.5',
        'active' => '0',
        'level' => '2',
        'ids' => ['1', '2'],
        '2fa' => '1',
    ]));

    expect($dto->age)->toBe(42)
        ->and($dto->score)->toBe(1.5)
        ->and($dto->active)->toBeFalse()
        ->and($dto->level)->toBe(2)
        ->and($dto->ids)->toBe([1, 2])
        ->and($dto->_2fa)->toBeTrue();
});

// The rule set accepts the text a form writes for a boolean, and `(bool) 'false'` is
// `true`: the cast has to read the text, not its truthiness.
it('reads the text of a boolean as the boolean it spells', function (string $text, bool $expected): void {
    $dto = NewUserInputDto::from(multipartPayload(['active' => $text, '2fa' => $text]));

    expect($dto->active)->toBe($expected)
        ->and($dto->_2fa)->toBe($expected);
})->with([
    'false' => ['false', false],
    'true' => ['true', true],
    'zero' => ['0', false],
    'one' => ['1', true],
]);

// `(int) $payload` over a list the validator already proved is one.
it('builds a nested list of lists with its own casts', function (): void {
    $dto = NewUserInputDto::from(multipartPayload(['matrix' => [['1', '2'], ['3']]]));

    expect($dto->matrix)->toBe([[1, 2], [3]]);
});

// A JSON body hands `validated()` a whole number written as a float as it was sent, and the cast makes it the integer it
// is: `intval()` of a list element, and `(int)` of a field.
it('casts the whole floats a JSON body delivers for a list of lists to integers', function (): void {
    $dto = NewUserInputDto::from(multipartPayload(['matrix' => [[1.0, 2e0], [3.0]]]));

    expect($dto->matrix)->toBe([[1, 2], [3]]);
});

// A `null` element of a list of nullable lists passes the rules, so the closure that
// converts each element must accept it: `array $item` made it a 500.
it('lets a nullable element of a list of lists be null', function (): void {
    $dto = NewUserInputDto::from(multipartPayload(['matrix' => [['1'], null]]));

    expect($dto->matrix)->toBe([[1], null]);
});

// `CarbonImmutable::parse(null)` is the current time: a nullable date has to be
// tested before anything converts it.
it('keeps a null date null instead of turning it into now', function (): void {
    $dto = NewUserInputDto::from(multipartPayload(['born_on' => null]));

    expect($dto->born_on)->toBeNull();
});

// The rule set accepts a fraction of any length, and `toRfc3339String()` would drop it
// on the way to mass assignment. Carbon holds microseconds, and so does `toArray()`.
it('keeps the fraction of a date-time on the way back out', function (): void {
    $dto = NewUserInputDto::from(multipartPayload(['seen_at' => '2026-10-03T13:52:51.123456789Z']));

    expect($dto->toArray()['seen_at'])->toBe('2026-10-03T13:52:51.123456+00:00');
});

it('parses the dates the rule set accepted', function (): void {
    $dto = NewUserInputDto::from(multipartPayload([
        'born_on' => '1990-01-02',
        'seen_at' => '2026-10-03T13:52:51.123456789Z',
        'visits' => ['2026-10-03T13:52:51Z'],
    ]));

    expect($dto->born_on)->toBeInstanceOf(CarbonImmutable::class)
        ->and($dto->born_on?->toDateString())->toBe('1990-01-02')
        ->and($dto->seen_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($dto->visits)->toHaveCount(1);
});

it('builds nested DTOs', function (): void {
    $dto = NewUserInputDto::from(multipartPayload([
        'address' => ['street' => '1 Main St', 'parent' => ['street' => '2 Side St']],
        'profile' => ['bio' => 'Hello'],
        'roles' => [['name' => 'admin'], ['name' => 'member']],
    ]));

    expect($dto->address)->toBeInstanceOf(AddressInputDto::class)
        ->and($dto->address->parent)->toBeInstanceOf(AddressInputDto::class)
        ->and($dto->toArray()['address']['parent'])->toBe(['street' => '2 Side St'])
        ->and($dto->roles)->toHaveCount(2);
});

it('hands an upload through untouched', function (): void {
    $file = UploadedFile::fake()->create('a.png', 1, 'image/png');

    expect(NewUserInputDto::from(multipartPayload(['avatar' => $file]))->avatar)->toBe($file);
});

// The reason the type exists, asserted the way `request-validation.md` states it:
// a field the client did not send must not be written back as `null`.
it('does not write a null over a field the client did not send', function (): void {
    $dto = NewUserPartialInputDto::from(['email' => 'ada@example.test']);

    expect($dto->nickname)->toBeInstanceOf(Optional::class)
        ->and($dto->toArray())->toBe(['email' => 'ada@example.test']);
});

// ...and a `null` the client did send on purpose is written.
it('writes a null the client sent on purpose', function (): void {
    $dto = NewUserPartialInputDto::from(['nickname' => null]);

    expect($dto->nickname)->toBeNull()
        ->and($dto->toArray())->toBe(['nickname' => null]);
});

it('writes the contract\'s keys back out, the way the contract spells them', function (): void {
    $dto = NewUserInputDto::from(multipartPayload([
        'born_on' => '1990-01-02',
        'seen_at' => '2026-10-03T13:52:51Z',
        'roles' => [['name' => 'admin']],
        'visits' => ['2026-10-03T13:52:51Z'],
        'user-id' => 'u1',
        '2fa' => '1',
        'ids' => ['1'],
    ]));

    expect($dto->toArray())->toBe([
        'email' => 'ada@example.test',
        'born_on' => '1990-01-02',
        'nickname' => null,
        'address' => ['street' => '1 Main St'],
        'seen_at' => '2026-10-03T13:52:51.000000+00:00',
        'ids' => [1],
        'roles' => [['name' => 'admin']],
        'visits' => ['2026-10-03T13:52:51.000000+00:00'],
        'user-id' => 'u1',
        '2fa' => true,
    ]);
});

// A DTO returned from a controller becomes a JSON response with nothing
// registered, which is what `JsonSerializable` is there for.
it('serializes to the same array', function (): void {
    $dto = NewUserInputDto::from(multipartPayload());

    expect(json_decode((string) json_encode($dto), true))->toBe($dto->toArray());
});

// `Illuminate\Support\Optional` is the class behind `optional()`, and the one an
// IDE auto-imports. The golden files import this package's, explicitly.
it('imports the package\'s Optional and not Laravel\'s', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Generated/Data/NewUserInputDto.php');

    expect($source)->toContain('use Gcob\\LaraSpecFirst\\Data\\Optional;')
        ->and($source)->not->toContain('Illuminate\\Support\\Optional');
});

/*
 * The whole path, through Laravel: a PATCH reaches the generated request, its
 * rule set validates, `dto()` hands back the partial DTO, and `toArray()` is
 * what a controller would pass to `$model->update()`.
 *
 * The class under test is the committed golden `UpdateUserRequest`, which is
 * what the build writes for the PATCH of `tests/Fixtures/input-dto-golden.yaml`.
 */

/**
 * One PATCH, as JSON, through the real kernel.
 *
 * @param  array<string, mixed>  $payload
 * @return array{0: int, 1: array<string, mixed>}
 */
function patchUser(array $payload): array
{
    Route::patch('/_generated/users/{id}', function (UpdateUserRequest $request, string $id) {
        $data = $request->dto();

        return response()->json([
            'type' => $data::class,
            'array' => $data->toArray(),
            'validated' => array_keys($request->validated()),
        ]);
    });

    $response = app(HttpKernel::class)->handle(Request::create(
        '/_generated/users/1',
        'PATCH',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        (string) json_encode($payload),
    ));

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) $response->getContent(), true) ?? [];

    return [$response->getStatusCode(), $decoded];
}

// The data loss `request-validation.md` names: a DTO whose absent properties
// arrived as `null` would have `update()` write nulls over stored columns.
it('does not write a null over a column the PATCH did not send', function (): void {
    [$status, $body] = patchUser(['email' => 'ada@example.test']);

    expect($status)->toBe(200)
        ->and($body['type'])->toBe(NewUserPartialInputDto::class)
        ->and($body['array'])->toBe(['email' => 'ada@example.test']);
});

it('writes a null the PATCH sent on purpose', function (): void {
    [$status, $body] = patchUser(['nickname' => null]);

    expect($status)->toBe(200)
        ->and($body['array'])->toBe(['nickname' => null]);
});

it('casts what the rule set accepted', function (): void {
    [$status, $body] = patchUser(['age' => '42', 'level' => '2', 'ids' => ['1', '2']]);

    expect($status)->toBe(200)
        ->and($body['array'])->toBe(['age' => 42, 'level' => 2, 'ids' => [1, 2]]);
});

// The DTO sits beside `validated()` and does not replace it.
it('leaves validated() returning the array of what was sent', function (): void {
    [, $body] = patchUser(['email' => 'ada@example.test', 'age' => 30]);

    expect($body['validated'])->toBe(['email', 'age']);
});

// A payload the rule set refuses never becomes a DTO, which is what makes the
// casts safe: a bad value never gets as far as `from()`.
it('refuses what the rule set refuses before any DTO exists', function (): void {
    [$status, $body] = patchUser(['age' => 'forty']);

    expect($status)->toBe(422)
        ->and(array_keys((array) ($body['errors'] ?? [])))->toBe(['age']);
});

/**
 * An `Address` that holds `$levels` more of itself as `parent`, each with the street the schema requires.
 *
 * @return array<string, mixed>
 */
function addressDeep(int $levels): array
{
    $address = ['street' => 'level '.$levels];

    for ($level = $levels - 1; $level >= 0; $level--) {
        $address = ['street' => 'level '.$level, 'parent' => $address];
    }

    return $address;
}

// The rules used to stop at the recursion, so `parent: "oops"` passed validation and the node
// reached the controller as it arrived. `Address` states no `x-max-depth`, so the request reads
// three levels of `parent`, and a value that is not an address is refused there with a 422.
it('refuses a recursive node that is not the schema it points back at', function (): void {
    [$status, $body] = patchUser(['address' => ['street' => 'x', 'parent' => 'oops']]);

    expect($status)->toBe(422)
        ->and(array_keys((array) ($body['errors'] ?? [])))->toBe(['address.parent']);
});

/**
 * The files the build would write for a fixture contract, with the classes loaded under a namespace of its own.
 *
 * The golden files cover a recursion that is not nullable. These cover the shapes that behave differently at the cut (a
 * list, and a schema that allows `null`) and a recursive pair, and a golden file for each would be one nothing else
 * reads. A namespace is loaded once, whatever the number of tests that ask for it.
 *
 * @param  bool  $reversed  the operations in the opposite order, which must write the same classes
 * @return array<string, string> the contents of each file, by its path under the generated root
 */
function generatedFrom(string $fixture, string $namespace, bool $reversed = false): array
{
    static $files = [];

    if (isset($files[$namespace])) {
        return $files[$namespace];
    }

    $operations = extractFixture($fixture);
    ['requests' => $requests, 'plan' => $plan] = plannedRequests($reversed ? array_reverse($operations) : $operations);
    $dataEmitter = new InputDtoEmitter($namespace, 'tests/Fixtures/'.$fixture);
    $requestEmitter = new FormRequestEmitter($namespace, 'tests/Fixtures/'.$fixture);
    $generated = [
        ...array_map($dataEmitter->emit(...), $plan->dtos),
        ...array_map($requestEmitter->emit(...), $requests),
    ];

    $directory = sys_get_temp_dir().'/lsf-recursion-'.bin2hex(random_bytes(4));
    mkdir($directory);

    try {
        foreach ($generated as $index => $file) {
            file_put_contents($path = $directory.'/'.$index.'.php', $file->contents);
            require $path;
            $files[$namespace][$file->relativePath] = $file->contents;
        }
    } finally {
        array_map(unlink(...), glob($directory.'/*.php') ?: []);
        rmdir($directory);
    }

    ksort($files[$namespace]);

    return $files[$namespace];
}

/**
 * A class the build wrote for a fixture, by its name under the generated namespace.
 *
 * @return class-string
 */
function generatedClass(string $namespace, string $relativeName): string
{
    $class = $namespace.'\\'.$relativeName;

    if (! class_exists($class)) {
        throw new RuntimeException('The build wrote no class '.$class);
    }

    return $class;
}

/**
 * One JSON request through the real kernel, to the `dto()` of a generated request.
 *
 * @param  class-string  $request
 * @param  array<string, mixed>  $payload
 */
function dtoOfPost(string $request, array $payload): object
{
    $dto = null;
    $route = '/_generated/'.md5($request);

    Route::post($route, function () use ($request, &$dto) {
        $dto = app($request)->dto();

        return response()->json([]);
    });

    $response = app(HttpKernel::class)->handle(Request::create(
        $route,
        'POST',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        (string) json_encode($payload),
    ));

    if (! is_object($dto)) {
        throw new RuntimeException(sprintf('`%s` refused the payload with a %d: %s', $request, $response->getStatusCode(), $response->getContent()));
    }

    return $dto;
}

/**
 * What a DTO holds at the end of a path of property names and list positions.
 */
function dtoAt(object $dto, string|int ...$path): mixed
{
    $value = $dto;

    foreach ($path as $step) {
        $value = match (true) {
            is_array($value) => $value[$step],
            is_object($value) => $value->{$step},
            default => throw new RuntimeException(sprintf('Nothing at `%s` in %s.', $step, implode('.', $path))),
        };
    }

    return $value;
}

// The request validates down to the depth the schema states, so the DTO is one class at every level. `Address` is not
// nullable and states no depth (three), so the key below the last level is absent: `Optional`. The two shapes the
// golden files do not hold are built from the fixture: a nullable schema, where `null` is the value that ends a tree,
// and a list, where an empty one does.
it('builds nested input DTOs down to the depth', function (): void {
    $namespace = 'Gcob\\LaraSpecFirst\\Tests\\Generated\\RecursionDepth';
    generatedFrom('recursion-dto-depth.yaml', $namespace);
    $tree = generatedClass($namespace, 'Requests\\CreateTreeRequest');
    $node = generatedClass($namespace, 'Data\\NodeInputDto');
    $category = generatedClass($namespace, 'Data\\CategoryInputDto');

    $user = dtoOfPost(UpdateUserRequest::class, ['address' => addressDeep(3)]);

    expect(get_debug_type(dtoAt($user, 'address')))->toBe(AddressInputDto::class)
        ->and(get_debug_type(dtoAt($user, 'address', 'parent')))->toBe(AddressInputDto::class)
        ->and(get_debug_type(dtoAt($user, 'address', 'parent', 'parent')))->toBe(AddressInputDto::class)
        ->and(dtoAt($user, 'address', 'parent', 'parent', 'parent'))->toBeInstanceOf(AddressInputDto::class)
        ->and(dtoAt($user, 'address', 'parent', 'parent', 'parent', 'street'))->toBe('level 3')
        // The key below the last level the request validates.
        ->and(dtoAt($user, 'address', 'parent', 'parent', 'parent', 'parent'))->toBeInstanceOf(Optional::class);

    $ended = dtoOfPost($tree, ['tree' => ['label' => 'a', 'next' => ['label' => 'b', 'next' => null]]]);

    expect(get_debug_type(dtoAt($ended, 'tree')))->toBe($node)
        ->and(get_debug_type(dtoAt($ended, 'tree', 'next')))->toBe($node)
        ->and(dtoAt($ended, 'tree', 'next', 'label'))->toBe('b')
        ->and(dtoAt($ended, 'tree', 'next', 'next'))->toBeNull();

    $absent = dtoOfPost($tree, ['tree' => ['label' => 'a', 'next' => ['label' => 'b']]]);

    expect(dtoAt($absent, 'tree', 'next', 'next'))->toBeInstanceOf(Optional::class);

    $categories = dtoOfPost(generatedClass($namespace, 'Requests\\CreateCategoryRequest'), [
        'name' => 'a',
        'children' => [['name' => 'b', 'children' => [['name' => 'c', 'children' => []]]]],
    ]);

    expect(get_debug_type($categories))->toBe($category)
        ->and(get_debug_type(dtoAt($categories, 'children', 0)))->toBe($category)
        ->and(get_debug_type(dtoAt($categories, 'children', 0, 'children', 0)))->toBe($category)
        ->and(dtoAt($categories, 'children', 0, 'children', 0, 'children'))->toBe([]);
});

// The ceiling lowers a depth the contract states (20 on a binary tree) to the one the rules fit (7 crossings, see
// `RuleSetBuilderTest`), and the DTO is typed down to that applied depth, on both sides: the last level the request
// validates is a `TreeInputDto`, and the key below it is the cut.
it('types a tree whose depth was lowered down to the applied depth', function (string $side): void {
    $namespace = 'Gcob\\LaraSpecFirst\\Tests\\Generated\\TreeCeiling';
    generatedFrom('recursion-binary-tree-deep.yaml', $namespace);
    $tree = generatedClass($namespace, 'Data\\TreeInputDto');

    $payload = ['value' => 'level 7'];

    for ($level = 6; $level >= 0; $level--) {
        $payload = ['value' => 'level '.$level, $side => $payload];
    }

    $dto = dtoOfPost(generatedClass($namespace, 'Requests\\CreateTreeRequest'), $payload);

    for ($level = 1; $level <= 7; $level++) {
        $path = array_fill(0, $level, $side);

        expect(get_debug_type(dtoAt($dto, ...$path)))->toBe($tree)
            ->and(dtoAt($dto, ...[...$path, 'value']))->toBe('level '.$level);
    }

    expect(dtoAt($dto, ...array_fill(0, 8, $side)))->toBeInstanceOf(Optional::class);
})->with(['left', 'right']);

// The request writes no type rule below an untyped component, so a string there passes it, and a class built from that
// string is a `TypeError` and a 500. The DTO holds what arrived instead. An array that recurses through its items is a
// validated list, and the subtree stays in the DTO as it arrived.
it('keeps a recursion into a schema the request does not shape as it arrived, never a 500', function (): void {
    $namespace = 'Gcob\\LaraSpecFirst\\Tests\\Generated\\RecursionUntyped';
    generatedFrom('recursion-untyped.yaml', $namespace);

    $node = dtoOfPost(generatedClass($namespace, 'Requests\\CreateNodeRequest'), ['label' => 'a', 'parent' => 'oops']);
    $forest = dtoOfPost(generatedClass($namespace, 'Requests\\CreateForestRequest'), [
        'forest' => [['name' => 'a', 'children' => [['name' => 'b', 'children' => []]]]],
    ]);

    expect(dtoAt($node, 'parent'))->toBe('oops')
        ->and(dtoAt($forest, 'forest', 0, 'children'))->toBe([['name' => 'b', 'children' => []]]);
});

// A recursive pair is entered from both sides, by two operations. The build is run in both orders and the classes of each
// are loaded and executed: the same bytes, and `dto()` reads each side of the pair as the other's class. `Book.author` is
// one written site that is a marker from one side and the expanded schema from the other: a bare `$ref` and a `required`
// beside it are the class of `Author` in both, and a `properties` beside it is `mixed` in both (the class cannot carry it).
it('executes a recursive pair the same in both orders', function (string $fixture, bool $authorIsClass): void {
    $name = Str::studly(basename($fixture, '.yaml'));
    $authorsFirst = 'Gcob\\LaraSpecFirst\\Tests\\Generated\\'.$name.'AuthorsFirst';
    $booksFirst = 'Gcob\\LaraSpecFirst\\Tests\\Generated\\'.$name.'BooksFirst';

    $first = generatedFrom($fixture, $authorsFirst);
    $second = generatedFrom($fixture, $booksFirst, reversed: true);

    expect(array_keys($first))->toBe([
        'Data/AuthorInputDto.php',
        'Data/AuthorPartialInputDto.php',
        'Data/BookInputDto.php',
        'Data/BookPartialInputDto.php',
        'Requests/CreateAuthorRequest.php',
        'Requests/CreateBookRequest.php',
    ])
        ->and(str_replace($booksFirst, $authorsFirst, implode("\n", $second)))->toBe(implode("\n", $first));

    foreach ([$authorsFirst, $booksFirst] as $namespace) {
        $author = generatedClass($namespace, 'Data\\AuthorInputDto');
        $book = generatedClass($namespace, 'Data\\BookInputDto');

        $fromAuthor = dtoOfPost(generatedClass($namespace, 'Requests\\CreateAuthorRequest'), [
            'name' => 'Ada',
            'books' => [['title' => 'Notes', 'author' => ['name' => 'Charles', 'books' => []]]],
        ]);

        expect(get_debug_type($fromAuthor))->toBe($author)
            ->and(get_debug_type(dtoAt($fromAuthor, 'books', 0)))->toBe($book);

        $fromBook = dtoOfPost(generatedClass($namespace, 'Requests\\CreateBookRequest'), [
            'title' => 'Notes',
            'author' => ['name' => 'Ada', 'books' => [['title' => 'More']]],
        ]);

        expect(get_debug_type($fromBook))->toBe($book);

        if ($authorIsClass) {
            expect(get_debug_type(dtoAt($fromAuthor, 'books', 0, 'author')))->toBe($author)
                ->and(dtoAt($fromAuthor, 'books', 0, 'author', 'books'))->toBe([])
                ->and(get_debug_type(dtoAt($fromBook, 'author')))->toBe($author)
                ->and(get_debug_type(dtoAt($fromBook, 'author', 'books', 0)))->toBe($book)
                ->and(dtoAt($fromBook, 'author', 'books', 0, 'author'))->toBeInstanceOf(Optional::class);
        } else {
            expect(dtoAt($fromAuthor, 'books', 0, 'author'))->toBeArray()
                ->and(dtoAt($fromBook, 'author'))->toBeArray();
        }
    }
})->with([
    'a bare $ref' => ['recursion-pair.yaml', true],
    'a required beside the $ref' => ['recursion-pair-required.yaml', true],
    'properties beside the $ref' => ['recursion-pair-properties.yaml', false],
    'an Author with no type' => ['recursion-pair-untyped.yaml', false],
]);

it('refuses a node that is wrong at the last level the schema validates', function (): void {
    $payload = ['address' => addressDeep(2)];
    $payload['address']['parent']['parent']['parent'] = 'oops';

    [$status, $body] = patchUser($payload);

    expect($status)->toBe(422)
        ->and(array_keys((array) ($body['errors'] ?? [])))->toBe(['address.parent.parent.parent']);
});

// A deeper payload is stricter than the contract, which is what the finding in the generated file says.
it('refuses a payload deeper than the depth, on the first field below it', function (): void {
    [$status, $body] = patchUser(['address' => addressDeep(4)]);

    expect($status)->toBe(422)
        ->and(array_keys((array) ($body['errors'] ?? [])))->toBe(['address.parent.parent.parent.parent']);
});

// Laravel's `missing` asks for the key to be absent, so an empty value is refused at the cut as well: a
// typed DTO is never built from `[]` below the depth. `prohibited` let all three through.
it('refuses an empty value at the depth as it refuses any other', function (mixed $empty): void {
    $payload = ['address' => addressDeep(3)];
    $payload['address']['parent']['parent']['parent']['parent'] = $empty;

    [$status, $body] = patchUser($payload);

    expect($status)->toBe(422)
        ->and(array_keys((array) ($body['errors'] ?? [])))->toBe(['address.parent.parent.parent.parent']);
})->with([
    'null' => [null],
    'an empty string' => [''],
    'an empty list' => [[]],
]);

// A map's keys are the data: the DTO holds each value under the key it arrived with, converted by its schema, and
// `"2024"` is the integer key `2024` since that is what PHP makes of it (the docblock says `array-key` for that).
// `from()` is what `validated()` hands a multipart body, where an integer arrives as text.
it('builds each value of a map property, keeping its keys', function (): void {
    $namespace = 'Gcob\\LaraSpecFirst\\Tests\\Generated\\MapBodies';
    generatedFrom('map-bodies.yaml', $namespace);
    $thing = generatedClass($namespace, 'Data\\CreateThingInputDto');
    $pet = generatedClass($namespace, 'Data\\PetInputDto');
    $label = generatedClass($namespace, 'Data\\CreateThingLabelsValueInputDto');

    $form = $thing::from(['counts' => ['a' => '42', 'b' => '7']]);

    expect(dtoAt($form, 'counts'))->toBe(['a' => 42, 'b' => 7]);

    $json = dtoOfPost(generatedClass($namespace, 'Requests\\CreateThingRequest'), [
        'counts' => [2024 => 5, 'b' => 6],
        'pets' => ['rex' => ['name' => 'Rex', 'age' => 3], 'tom' => ['name' => 'Tom']],
        'seen' => ['first' => '2026-01-02T03:04:05+00:00'],
        'scores' => ['a' => [1, 2], 'b' => []],
        'labels' => ['x' => ['text' => 'hello']],
        'open' => ['anything' => ['nested' => [1]]],
    ]);

    expect(dtoAt($json, 'counts'))->toBe([2024 => 5, 'b' => 6])
        ->and(array_keys((array) dtoAt($json, 'counts'))[0])->toBeInt()
        ->and(get_debug_type(dtoAt($json, 'pets', 'rex')))->toBe($pet)
        ->and(dtoAt($json, 'pets', 'rex', 'name'))->toBe('Rex')
        ->and(dtoAt($json, 'pets', 'rex', 'age'))->toBe(3)
        ->and(dtoAt($json, 'pets', 'tom', 'age'))->toBeInstanceOf(Optional::class)
        ->and(dtoAt($json, 'seen', 'first'))->toBeInstanceOf(CarbonImmutable::class)
        ->and(dtoAt($json, 'scores'))->toBe(['a' => [1, 2], 'b' => []])
        ->and(get_debug_type(dtoAt($json, 'labels', 'x')))->toBe($label)
        ->and(dtoAt($json, 'open'))->toBe(['anything' => ['nested' => [1]]]);

    $written = $json instanceof Arrayable ? $json->toArray() : [];

    expect($written['pets'])->toBe(['rex' => ['name' => 'Rex', 'age' => 3], 'tom' => ['name' => 'Tom']])
        ->and($written['seen'])->toBe(['first' => '2026-01-02T03:04:05.000000+00:00'])
        ->and($written['labels'])->toBe(['x' => ['text' => 'hello']])
        ->and($written['counts'])->toBe([2024 => 5, 'b' => 6]);
});

/**
 * What Laravel's boot does with `config('app.timezone')`: PHP's default timezone, which `now()` uses and Eloquent reads
 * a stored date in. Both are set here, so a test says which one a generated DTO follows.
 */
function useAppTimezone(string $timezone, ?string $config = null): void
{
    config(['app.timezone' => $config ?? $timezone]);
    date_default_timezone_set($timezone);
}

afterEach(function (): void {
    date_default_timezone_set('UTC');
});

// Why: Eloquent's `datetime` cast keeps the clock digits of a value and drops its offset, so a request `date-time` that
// kept the client's offset was stored hours off. The property is set to the app timezone when the DTO is built and
// `toArray()` writes what the property holds, so the two never disagree (card #241, ADR 0025).
it('reads a date-time in the app timezone and writes that same value', function (string $timezone, string $sent, string $written): void {
    useAppTimezone($timezone);

    $dto = NewUserInputDto::from(multipartPayload(['seen_at' => $sent]));
    $seenAt = $dto->seen_at;

    expect($seenAt)->toBeInstanceOf(CarbonImmutable::class);
    assert($seenAt instanceof CarbonImmutable);
    expect($seenAt->getTimezone()->getName())->toBe($timezone)
        ->and($seenAt->equalTo(CarbonImmutable::parse($sent)))->toBeTrue()
        ->and($dto->toArray()['seen_at'])->toBe($written)
        ->and($dto->toArray()['seen_at'])->toBe($seenAt->format('Y-m-d\TH:i:s.uP'));
})->with([
    'an offset in a UTC app' => ['UTC', '2026-12-01T19:00:00.123456-05:00', '2026-12-02T00:00:00.123456+00:00'],
    'another offset in Toronto' => ['America/Toronto', '2026-12-01T19:00:00+02:00', '2026-12-01T12:00:00.000000-05:00'],
    'UTC in a Toronto summer' => ['America/Toronto', '2026-07-01T12:00:00Z', '2026-07-01T08:00:00.000000-04:00'],
    'nine fraction digits' => ['UTC', '2026-10-03T13:52:51.123456789Z', '2026-10-03T13:52:51.123456+00:00'],
]);

// Why: the timezone is set where the value is built, so a date-time nested in an object, in a list or in a map is set
// like a property is. A `date` is a calendar day and has no timezone to set (card #241, ADR 0025).
it('sets a date-time nested in an object, in a list and in a map to the app timezone', function (array $sent, array $path, ?string $expected): void {
    useAppTimezone('America/Toronto');
    $namespace = 'Gcob\\LaraSpecFirst\\Tests\\Generated\\RequestDateTimes';
    generatedFrom('request-date-times.yaml', $namespace);

    $dto = dtoOfPost(generatedClass($namespace, 'Requests\\CreateEventRequest'), [
        'title' => 'Gala',
        'starts_at' => '2026-12-01T19:00:00+02:00',
        ...$sent,
    ]);
    $key = implode('.', $path);
    $value = dtoAt($dto, ...array_map(static fn (string $step): string|int => ctype_digit($step) ? (int) $step : $step, $path));
    $written = data_get($dto instanceof Arrayable ? $dto->toArray() : [], $key);

    if ($expected !== null) {
        expect($written)->toBe($expected);

        return;
    }

    if (data_get($sent, $key) === null) {
        expect($value)->toBeNull()->and($written)->toBeNull();

        return;
    }

    expect($value)->toBeInstanceOf(CarbonImmutable::class);
    assert($value instanceof CarbonImmutable);
    expect($value->getTimezone()->getName())->toBe('America/Toronto')
        ->and($value->equalTo(CarbonImmutable::parse(data_get($sent, $key))))->toBeTrue()
        ->and($written)->toBe($value->format('Y-m-d\TH:i:s.uP'));
})->with([
    'a property' => [['starts_at' => '2026-12-01T19:00:00+02:00'], ['starts_at'], null],
    'a nested object' => [['venue' => ['opens_at' => '2026-12-01T19:00:00+02:00']], ['venue', 'opens_at'], null],
    'a list of objects' => [['sessions' => [['starts_at' => '2026-12-01T19:00:00+02:00']]], ['sessions', '0', 'starts_at'], null],
    'a list' => [['reminders' => ['2026-12-01T19:00:00Z']], ['reminders', '0'], null],
    'a nullable list item' => [['alarms' => [null, '2026-12-01T19:00:00+02:00']], ['alarms', '1'], null],
    'a null list item' => [['alarms' => [null, '2026-12-01T19:00:00+02:00']], ['alarms', '0'], null],
    'a nullable map value' => [['seen' => ['first' => '2026-12-01T19:00:00+02:00', 'gone' => null]], ['seen', 'first'], null],
    'a null map value' => [['seen' => ['first' => '2026-12-01T19:00:00+02:00', 'gone' => null]], ['seen', 'gone'], null],
    'a nullable property' => [['closes_at' => null], ['closes_at'], null],
    'a date' => [['day' => '2026-12-01'], ['day'], '2026-12-01'],
]);

// Why: a body that is a map carries its values whole under `additionalProperties`, and each one is set to the app
// timezone, keys kept (card #241, ADR 0025).
it('sets each date-time of a map body to the app timezone', function (): void {
    useAppTimezone('America/Toronto');
    $namespace = 'Gcob\\LaraSpecFirst\\Tests\\Generated\\RequestDateTimes';
    generatedFrom('request-date-times.yaml', $namespace);

    $dto = dtoOfPost(generatedClass($namespace, 'Requests\\CreateScheduleRequest'), [
        'opening' => '2026-12-01T19:00:00+02:00',
        'closing' => '2026-12-01T22:00:00Z',
    ]);
    $values = dtoAt($dto, 'additionalProperties');

    expect($values)->toBeArray()->and(array_keys((array) $values))->toBe(['opening', 'closing']);

    foreach ((array) $values as $key => $value) {
        expect($value)->toBeInstanceOf(CarbonImmutable::class);
        assert($value instanceof CarbonImmutable);
        expect($value->getTimezone()->getName())->toBe('America/Toronto')
            ->and($value->equalTo(CarbonImmutable::parse($key === 'opening' ? '2026-12-01T19:00:00+02:00' : '2026-12-01T22:00:00Z')))->toBeTrue();
    }

    expect($dto instanceof Arrayable ? $dto->toArray() : null)->toBe([
        'opening' => '2026-12-01T12:00:00.000000-05:00',
        'closing' => '2026-12-01T17:00:00.000000-05:00',
    ]);
});

// Why: the proof that matters is the stored value, not the string. A `datetime` cast writes the clock digits it is
// given, so `create($dto->toArray())` is right only when those digits are in the timezone Eloquent reads a stored date
// in, which is PHP's default, and not the config's when the two differ at run time (card #241, ADR 0025).
it('stores the right instant through a model\'s datetime cast', function (string $timezone, string $config, string $sent, string $stored): void {
    useAppTimezone($timezone, $config);
    config([
        'database.connections.request_date_times' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'database.default' => 'request_date_times',
    ]);
    DB::purge('request_date_times');
    Schema::create('events', static function ($table): void {
        $table->id();
        $table->string('title');
        $table->dateTime('starts_at');
    });
    $model = new class extends Model
    {
        protected $table = 'events';

        protected $guarded = [];

        public $timestamps = false;

        /** @return array<string, string> */
        protected function casts(): array
        {
            return ['starts_at' => 'datetime'];
        }
    };

    $namespace = 'Gcob\\LaraSpecFirst\\Tests\\Generated\\RequestDateTimes';
    generatedFrom('request-date-times.yaml', $namespace);
    $dto = dtoOfPost(generatedClass($namespace, 'Requests\\CreateEventRequest'), ['title' => 'Gala', 'starts_at' => $sent]);
    $created = $model->newQuery()->create($dto instanceof Arrayable ? $dto->toArray() : []);
    $readBack = $created->fresh()?->getAttribute('starts_at');

    expect(DB::table('events')->value('starts_at'))->toBe($stored)
        ->and($readBack)->toBeInstanceOf(DateTimeInterface::class);
    assert($readBack instanceof DateTimeInterface);
    expect(CarbonImmutable::instance($readBack)->equalTo(CarbonImmutable::parse($sent)))->toBeTrue();
})->with([
    'a UTC app' => ['UTC', 'UTC', '2026-12-01T19:00:00-05:00', '2026-12-02 00:00:00'],
    'a Toronto app' => ['America/Toronto', 'America/Toronto', '2026-12-01T19:00:00+02:00', '2026-12-01 12:00:00'],
    'a config changed only at run time' => ['America/Toronto', 'Asia/Tokyo', '2026-12-01T19:00:00+02:00', '2026-12-01 12:00:00'],
]);

// A merge patch merges a nested object into the stored one, so the partial type holds only what was sent at every
// level, and a list's items are whole values that keep their required names.
it('builds a nested object of a merge patch with Optional for what was not sent', function (): void {
    $dto = UpdateHomePartialInputDto::from(['address' => ['city' => 'Laval'], 'rooms' => [['name' => 'Kitchen']]]);
    $address = $dto->address instanceof Optional ? null : $dto->address;
    $rooms = $dto->rooms instanceof Optional ? [] : $dto->rooms;

    expect($address?->street)->toBeInstanceOf(Optional::class)
        ->and($address?->city)->toBe('Laval')
        ->and($rooms)->toHaveCount(1)
        ->and($rooms[0])->toBeInstanceOf(UpdateHomeRoomsItemInputDto::class)
        ->and($rooms[0]->name)->toBe('Kitchen')
        ->and($dto->toArray())->toBe(['address' => ['city' => 'Laval'], 'rooms' => [['name' => 'Kitchen']]])
        ->and(UpdateHomePartialInputDto::from(['address' => ['city' => 'Laval']])->toArray())->toBe(['address' => ['city' => 'Laval']]);
});
