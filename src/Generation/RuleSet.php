<?php

declare(strict_types=1);

namespace Gcob\LaraSpecFirst\Generation;

use Gcob\LaraSpecFirst\Contract\Schema;
use Gcob\LaraSpecFirst\Validation\MultipleOf;
use Gcob\LaraSpecFirst\Validation\NullOrAbsent;
use Gcob\LaraSpecFirst\Validation\WholeNumber;

/**
 * What one operation's `rules()` returns, and what the build could not put in it.
 *
 * **The two halves travel together because neither is complete alone.** A rule set on its own says what is enforced and
 * stays silent about the rest, which is precisely the failure this package exists against: a constraint that maps to
 * nothing has to be reported by name, never dropped and never approximated by a looser rule. So every keyword the build
 * did not translate leaves a finding here, and the generated file prints it where the reader already is.
 *
 * @see docs/guide/code-generation/request-validation.md — "Every constraint maps or reports"
 */
final readonly class RuleSet
{
    /**
     * @param  array<string, list<string|InRule|MultipleOf|NullOrAbsent|WholeNumber>>  $rules  one entry per rule key,
     *                                                                                         in the order the document
     *                                                                                         writes the fields: the
     *                                                                                         body's first, then the
     *                                                                                         query parameters
     * @param  list<string>  $findings  what the build read and did not act on, one line each. Each one is exactly one
     *                                  of four kinds: a gap (it has an entry in `$unenforced`), a request stricter than
     *                                  the contract (`$stricter`), information (`$information`) or a fault in the
     *                                  document (`$documentFaults`)
     * @param  list<string>|null  $closedKeys  the body's top-level property names when its schema forbids any other,
     *                                         and null when it does not. A root has no field for `array:` to sit on, so
     *                                         the emitter turns these into an `after()` check
     * @param  Schema|null  $body  the body schema the rules were built from, as written, so the input DTO is derived
     *                             from the same statement and cannot disagree about which media type was read
     * @param  bool  $multipart  whether `multipart/form-data` is the only media type read, which is the one body a part
     *                           can be a file in. The DTO asks the same question the rules did, and takes the answer
     *                           from here
     * @param  list<string>  $queryKeys  the keys the `query` parameters that have a rule arrive under, each once: the
     *                                   name PHP delivers (`page` for `page[size]`), which is the name itself for most.
     *                                   The emitted request reads exactly these from the query string and everything
     *                                   else from the body, so each rule key has one source
     * @param  array<string, list<string>>  $formPaths  for a body read only as a form, where `dto()` finds the value of
     *                                                  each name PHP rewrites: the contract's name => the path it is
     *                                                  delivered under
     * @param  array<string, string>  $uncheckedNames  the top-level names the request cannot fully check when a form
     *                                                 sends them (no rule for them, or a rule the array a form builds
     *                                                 for the names nested under them stands in for), by the reason.
     *                                                 The DTO cannot ask for them
     * @param  bool  $jsonRoot  whether the body is an object read as JSON, so the request refuses a JSON root that is
     *                          not one
     * @param  bool  $nullableRoot  whether that root may be `null`, which the schema then allows
     * @param  bool  $requiredRoot  whether the body is required, so the request refuses an empty content: no rule does
     *                              when every property is optional
     * @param  string  $rootKey  the key the request's own failures about the body are answered on, which no top-level
     *                           name of the contract is
     * @param  array<string, list<string>>  $unenforced  each keyword the contract wrote that this rule set reads and
     *                                                   enforces nothing for, by the fields it was left unenforced on.
     *                                                   Data where `findings` is prose, so a report can group, count
     *                                                   and gate on it without reading a sentence, and narrower on
     *                                                   purpose: only a gap has an entry here, and every gap has at
     *                                                   least one, so a request is left unenforced exactly when this is
     *                                                   not empty (or a document fault is written)
     * @param  list<string>  $documentFaults  what the document writes that is wrong and nothing was read from (an
     *                                        `encoding` entry for a part the body does not declare, a `contentType`
     *                                        that is not a string): findings too, and data besides so the doctor can
     *                                        report them as document faults
     * @param  list<string>  $stricter  the findings that say the request is stricter than the contract, which are in
     *                                  `findings` too. Nothing is left unenforced by one, so the build does not count a
     *                                  request for them alone
     * @param  array<string, string>  $requiredOnceSent  the keys the body must carry once it is sent, for an optional
     *                                                   body and for a required body whose root allows `null`, which
     *                                                   the rules ask for only through a sibling: the name as written
     *                                                   => the rule its failure carries (`present` or `required`). A
     *                                                   rule cannot see `{}`, so the request reads the raw content
     * @param  array<string, list<string>>  $whenNotArray  the rule keys of a `query` name or a form body's that sits
     *                                                     above names PHP nests under it (`page` above `page[size]`),
     *                                                     or the key of a closed form level that no rule judges but a
     *                                                     name below it, each with the path PHP delivers it under: the
     *                                                     request judges them only when their value is not an array,
     *                                                     which is what the nested names are
     * @param  list<string>  $dropsArray  the keys of `$whenNotArray` with no rule on any name below them: the request
     *                                    drops the array (`exclude`) where it would keep it (`array`) beside a rule
     * @param  array<string, list<string>>  $arrayKeys  the keys of `$whenNotArray` whose array branch holds the keys
     *                                                  the contract declares below the name (or below that key), for a
     *                                                  closed body: the branch is `array:size` (`array:b`, then
     *                                                  `exclude`, when the array is dropped), so an undeclared key
     *                                                  beside the nested names is refused. A key not here keeps `array`
     *                                                  (or `exclude`): a level with a key `array:` cannot name, such as
     *                                                  a `*` name's
     * @param  list<string>  $information  the findings that lose no constraint, which are in `findings` too: a body key
     *                                     a `query` parameter shadows, a name a form rewrites, a `readOnly` field that
     *                                     is required, two media types over one schema, the optional fields of a `PUT`,
     *                                     a required name no `properties` declares, an untyped field that states
     *                                     nothing else. Nothing is left unenforced by one, so the build does not count
     *                                     a request for them alone
     * @param  list<string>  $scalarNames  for a body read only as a form: the keys of the validated data whose value
     *                                     `dto()` reads only when it is not an array. A name above the names a form
     *                                     nests under it (`page` above `page[size]`) is the contract's own name for it,
     *                                     and the key two names deliver under one (`user_name`) is the key itself: the
     *                                     array a form builds for the names below is theirs, never the property's
     * @param  bool  $mapRoot  whether the body is an object with no declared property, a map or an open object, so its
     *                         keys are all undeclared: `dto()` hands the DTO every body key and no `query` key
     * @param  array<string, array<int, list<string>>>  $undeclaredKeys  the rule keys written under the wildcard of a
     *                                                                   map that sits beside declared properties, each
     *                                                                   by the names a step of the key must not be for
     *                                                                   the value rules to apply (`meta.*` =>
     *                                                                   `[1 => ['id']]`: its second step is not `id`).
     *                                                                   The declared keys keep their own rules and only
     *                                                                   the undeclared ones get the value schema's. The
     *                                                                   emitter writes each as the key's value, an
     *                                                                   `UndeclaredKeys` around the rules, and the
     *                                                                   names are strings: a declared `"2024"` is an
     *                                                                   integer as an array key
     * @param  list<array{steps: list<string>, spared?: array<int, list<string>>}>  $commaLists  the arrays a client
     *                                                                                           writes as one
     *                                                                                           comma-separated string,
     *                                                                                           as the steps of their
     *                                                                                           keys and the names a
     *                                                                                           `*` step spares: what
     *                                                                                           the request splits
     * @param  bool  $partialBody  whether the body is read as a partial update, a `PATCH` or a merge patch (a JSON
     *                             merge patch is partial whatever the method): its top-level names are all `sometimes`,
     *                             so `dto()` reads the partial type, since a full one's `from()` would read a name the
     *                             rules let through absent
     * @param  bool  $partialNested  whether the nested objects of the body, outside an array's items, read their
     *                               required list as empty too: a merge patch read alone. `dto()` then reads a partial
     *                               type for each of them, since a full one's `from()` would read a name the rules let
     *                               through absent
     */
    public function __construct(
        public array $rules = [],
        public array $findings = [],
        public ?array $closedKeys = null,
        public ?Schema $body = null,
        public bool $multipart = false,
        public array $queryKeys = [],
        public bool $jsonRoot = false,
        public bool $nullableRoot = false,
        public array $formPaths = [],
        public array $uncheckedNames = [],
        public bool $requiredRoot = false,
        public string $rootKey = 'body',
        public array $unenforced = [],
        public array $documentFaults = [],
        public array $stricter = [],
        public array $requiredOnceSent = [],
        public array $whenNotArray = [],
        public array $dropsArray = [],
        public bool $mapRoot = false,
        public array $information = [],
        public array $scalarNames = [],
        public array $arrayKeys = [],
        public array $undeclaredKeys = [],
        public array $commaLists = [],
        public bool $partialBody = false,
        public bool $partialNested = false,
    ) {}

    /**
     * Whether the build read something and enforced nothing for it: a gap, which always has an entry, or a fault in the
     * document. The same two records `spec:doctor` reports from, so the build counts a request exactly when the doctor
     * reports it.
     */
    public function leavesUnenforced(): bool
    {
        return $this->unenforced !== [] || $this->documentFaults !== [];
    }

    /**
     * Whether any rule is an enumeration, which is what decides whether the emitted file imports `Rule`.
     */
    public function usesInRule(): bool
    {
        foreach ($this->rules as $rules) {
            foreach ($rules as $rule) {
                if ($rule instanceof InRule) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the emitted file calls `Rule`: for an enumeration, or to judge a name only when its value is not an
     * array.
     */
    public function usesRule(): bool
    {
        return $this->whenNotArray !== [] || $this->usesInRule();
    }

    /**
     * Whether any rule is the package's own "null or absent", which is what decides whether the emitted file imports
     * it.
     */
    public function usesNullOrAbsent(): bool
    {
        foreach ($this->rules as $rules) {
            foreach ($rules as $rule) {
                if ($rule instanceof NullOrAbsent) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether any rule is the package's own "whole number", which is what decides whether the emitted file imports it.
     */
    public function usesWholeNumber(): bool
    {
        foreach ($this->rules as $rules) {
            foreach ($rules as $rule) {
                if ($rule instanceof WholeNumber) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether any rule is the package's own "multiple of", which is what decides whether the emitted file imports it.
     */
    public function usesMultipleOf(): bool
    {
        foreach ($this->rules as $rules) {
            foreach ($rules as $rule) {
                if ($rule instanceof MultipleOf) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether any rule key is guarded by the names it spares, which is what decides whether the emitted file imports
     * `UndeclaredKeys`.
     */
    public function usesUndeclaredKeys(): bool
    {
        return $this->undeclaredKeys !== [];
    }

    /**
     * Whether the request splits a string into an array before it validates, so it writes `prepareForValidation()` and
     * imports `CommaLists`.
     */
    public function usesCommaLists(): bool
    {
        return $this->commaLists !== [];
    }

    public function isEmpty(): bool
    {
        return $this->rules === [];
    }
}
