---
title: "ADR 0028: A merge patch reads its nested objects as partial, with partial types of their own"
audience: Users and contributors
covers: >
    The decision that a body sent only as `application/merge-patch+json` reads the required list of every object it
    nests as empty, outside an array's items, and that its input DTO gets a partial type for each such object; what is
    partial (an inline object, a `$ref`, an `allOf`, a map's value object, each level of a recursion) and what is not
    (an object in an array's items, the query string); why the rules and the DTO read one flag; what a merge patch
    declared beside `application/json` or a form keeps, and counts; how one partial class serves every operation that
    reads it, whatever the document order; the two name collisions the build refuses; what `spec:doctor` counts; and the
    alternatives turned down. It replaces the passage of ADR 0026 on a nested object and its matching Consequences
    bullet.
read_before: >
    Asking why `{"address": {"city": "Laval"}}` passes a merge patch whose `address` requires `street`, why `dto()` has
    an `AddressPartialInputDto`, why an object in an array of a merge patch still asks for its required names, why a
    merge patch beside `application/json` still asks for a nested object's required names, why `spec:build` refuses a
    schema named `AddressPartial`, why a partial type is partial all the way down for a `PATCH` that shares it, or
    changing how a merge patch's nested objects are read.
tags: [decisions, code-generation, openapi]
---

# ADR 0028: A merge patch reads its nested objects as partial, with partial types of their own

> **In brief**
>
> - RFC 7396 merges a nested object into the stored one, so a body sent only as `application/merge-patch+json` reads the
>   required list of every object it nests as empty, at any depth, outside an array. An array is replaced whole, so an
>   object in its items keeps its list.
> - One flag, decided once in the rule set (`RuleSet::$partialNested`), tells the rules and the input DTO planner, so
>   the two cannot disagree. The DTO gets a partial type for each nested object a merge patch reaches
>   (`AddressPartialInputDto`), and only for those.
> - Beside `application/json` or a form over one schema, that other type decides: a nested object keeps its list, on
>   every method and under either `requests.patch` value, and the held list is a counted gap.
> - A partial class a merge patch reaches is partial all the way down for every operation that reads it, so one class
>   serves a merge patch and a `PATCH` that share a schema.
> - Turned down: the rules alone, keeping the counted gap, a partial twin for every nested object, partial for both
>   media types, refusing a shared schema, a third class name, and `null` as removal.
> - It replaces the passage of [ADR 0026](./0026-read-a-patch-body-by-its-media-type-then-the-app.md) on a nested
>   object. ADR 0026 keeps its wording.

**Status:** Accepted · **Card:** [#254](https://github.com/Gcob/lara-spec-first/issues/254) · **Pull request:**
[#262](https://github.com/Gcob/lara-spec-first/pull/262)

## Context

[ADR 0026](./0026-read-a-patch-body-by-its-media-type-then-the-app.md) reads a body sent as
`application/merge-patch+json` as a partial document: every top-level property is `sometimes`, the required list is read
as empty, and `dto()` returns the partial type. It stopped at the root. A nested object outside an array's items kept
its `required_array_keys`, and that was counted as a gap stricter than the contract, because the input DTO has one type
per nested object and its `from()` reads each required key directly: `{"address": {"city": "Laval"}}` has no `street`
for `from()` to read.

That reading does not hold for a merge patch. RFC 7396 merges a nested object into the stored one, so a client that
sends `{"address": {"city": "Laval"}}` changes the city and leaves the rest of the address as it is. A request that
answers `422` because `street` is missing refuses a document the media type the contract chose allows, which is the
looser-or-stricter question [ADR 0024](./0024-hold-rules-and-report-every-gap.md) asks about every reading.

Reading the nested list as empty in the rules alone would not do. A change to the rules only, tried against the real
kernel, makes `{"address": {"city": "Laval"}}` answer `500`: the rules let it through, and the full nested DTO's
`from()` reads a key that is not there. It is the same problem ADR 0026 solved for the root with one flag, and it needs
the same answer one level down.

This record replaces ADR 0026's passage "A nested object of a merge patch keeps its required list", and its Consequences
bullet on it. That passage also says the object is not counted "in the mixed case read as written, whose root gap
already covers every list". That clause was never true: the root gap names top-level names only, so a nested list held
beside `application/json` was stricter than the contract and not counted. This record counts it, and does not repeat the
clause. The parenthetical "(a nested object that requires names is counted, as for a merge patch alone)" in ADR 0026's
Decision no longer holds for a merge patch alone either, and holds for a merge patch beside another type, as below.

## Decision

**A merge patch read alone reads every nested object outside an array's items as partial, at any depth.** The required
list of the object is read as empty, so no `required_array_keys` is written and a name it drops records no `required`:

- an inline object, a `$ref`, and an `allOf` (merged before the object is read, so its merged list is the one read);
- a map's value object, since RFC 7396 merges a map's members like any object's;
- each level a recursion unrolls, which is walked as the object it expands to.

**An object in an array's items keeps its list, and so does every object below it.** RFC 7396 replaces an array whole,
so its items are complete values, and `children.0` and `children.0.parent` of a recursive `children` array both answer
`422` when `name` is missing. **The query string never reads a list as empty:** a `deepObject` parameter beside a merge
patch is not merged into anything.

**One predicate answers it: `RuleWalk::readsListAsEmpty()`.** The root asks the body's own flag (`partialBody`). Below
it, an object reads its list as empty when the merge patch is read alone, outside every array's items, and outside the
query string. Every site that reads `required` under a merge patch asks it, including the ones for a name the object
drops (a `*` key, a bracketed name) and for a dependent: a name nothing asks for is not recorded as asked for. A
`dependentRequired` in a nested object keeps its `present_with`, as the root's does under a partial body.

**It is information, one line per object.** A partial reading is a standard one
([ADR 0024](./0024-hold-rules-and-report-every-gap.md)), so each nested object whose schema requires names says, in the
generated file, that the merge patch merges it into the stored object and that its required list is read as empty,
naming the names. The object's required loop is skipped as a whole, so nothing is written about a `readOnly` or an
empty-list name that nothing asks for.

**One flag, decided once.** `RuleSet::$partialNested` is true when the nested objects outside an array's items read
their list as empty, that is, when a merge patch is read alone. The input DTO planner reads it and nothing else, as it
reads `partialBody` for the root, so the rules and the DTO answer one question in one place, and the `500` above cannot
happen.

**The DTO gets a partial type for each nested object a merge patch reaches.** The partial type of a body a merge patch
reads is partial all the way down outside an array's items. Each nested object is `<base>PartialInputDto`
(`AddressPartialInputDto` for `$ref: Address`, `ChangeEventSchedulePartialInputDto` for an inline `schedule` of
`changeEvent`), every property is `Optional`, and `toArray()` holds only what the client sent, at every level. The full
type stays full all the way down.

- **They exist only where a merge patch reaches the object.** A contract with no merge patch generates the same classes
  as before, and an object a merge patch does not reach has no partial twin.
- **An array's items keep the full type** (`list<AddressInputDto>`), the way the rules keep their list.
- **A map's value object is partial** (`array<array-key, UserTagsValuePartialInputDto>`).
- **A recursion points back at the partial class** (`CategoryPartialInputDto::$parent` is
  `Optional|CategoryPartialInputDto`), and its `children` items are `list<CategoryInputDto>`, level by level as the
  rules read them.

**One class serves every operation that reads it, so a partial class a merge patch reaches is partial all the way down
for all of them.** A schema's partial type can also be read by a `PATCH` under `requests.patch` set to `partial`, or by
an optional body, whose rules ask for the names of a nested object. One class name cannot have two shapes, and the
shallow shape would make a merge patch's `dto()` crash, so the deep one wins, as the planner already makes a property
`Optional` for every reader when one reader cannot promise it. For the `PATCH`, a nested property of that class may be
`Optional` although its rules always set it. The planner settles this before anything is written, by planning again when
a class built shallow turns out to be needed deep, so the classes do not depend on which operation comes first in the
document. Only the readers listed in a class's findings follow the document order.

**The findings say who really reads the class.** The planner records, on each deep partial class, the merge patch
operations that read it as their body or hold it as a nested object, and the emitter writes from that:

- a merge patch reads it as its body: it says so, and that an object it holds outside a list is a partial type too;
- a merge patch only holds it as a nested object: it names the operation, and says the patch merges the object into the
  stored one, so its required list is read as empty;
- every other reader of the class (a `PATCH`, an optional body) is named with the reason it is deep: its rules ask for
  the names each nested object requires, so they are always set there, and one class serves it and the merge patch;
- a class no operation reads directly, only a property of another DTO, says that instead of claiming a reader.

**Beside `application/json` or a form over one schema, the other media type decides, as for the root.** A merge patch
declared with `application/json` or a form is one rule set, and `application/json` reads a nested object's list as
written on every method and under either `requests.patch` value: the key lifts the top-level list of a `PATCH`, never a
nested object's, which is the app's reading for `application/json` and not a merge patch's. So the nested object keeps
its `required_array_keys`, the DTO keeps its full type there, and **the held list is a counted gap on every method** (a
`POST`, a `PUT`, a `PATCH` under `partial` or under `as_written`), under `stricterRequired`, with a sentence that names
the other media type and says a merge patch that leaves a name out answers `422`, which is stricter than the contract.
Its names join the root's entry when the root holds one, so the doctor's one finding names every held name. An object in
an array's items is not counted, since it is a whole value for the merge patch too.

**Two names the build refuses.** A class name is a base plus a suffix, so a nested partial type can meet another class:
a schema `AddressPartial` beside an `Address` a merge patch reaches gives one `AddressPartialInputDto` to two schemas,
and so does an inline property `schedule_partial` beside `schedule` in the same merge patch body. The existing refusal
for a class claimed twice (`UnusableNameException::inputDtoClaimedTwice()`) stops the build and names both positions.
Both contracts built before, since no merge patch was read then.

**What does not change.** `null` is a value, never a removal: a nested optional member is not nullable for being
optional, and `{"address": {"city": null}}` answers `422` unless the schema allows `null` there. A merge patch declared
over another schema than its sibling stays unread and counted, as ADR 0026 decides. `requests.patch` does not reach a
nested object of `application/json`. JSON Patch stays unread.

## Alternatives turned down

- **The rules alone.** Dropping the nested `required_array_keys` and nothing else answers `500` for the body it was
  meant to let through. The rules and the DTO must read one flag.
- **Keeping the counted gap** (ADR 0026's reading). It asks a merge patch client for names the media type it chose does
  not require, and counts that as the package's own limit when the package can read the object as RFC 7396 does.
- **A partial twin for every nested object of every body.** It adds classes to every app for a reading only a merge
  patch has, and a user who never declares one would see them.
- **Reading the nested list as empty for both media types in the mixed case.** It would let the `application/json`
  client leave out a name its schema requires, looser than the contract, which ADR 0024 forbids.
- **Refusing a schema that a merge patch and another partial update share.** It turns away a valid contract for a detail
  of class generation. One class that is partial all the way down, with a finding that names each reader, serves both.
- **A third class name for a merge patch's root type.** It adds a naming concept for a rare case, where the shared class
  already says what it is.
- **`null` as removal.** Unchanged from ADR 0026: a contract that wants `null` to remove a key declares the property
  nullable.

## Consequences

- **A merge patch read alone, nested objects included, writes no counted gap,** so `spec:doctor` has nothing to report
  for it and the build warning does not count it. A merge patch beside another media type is counted wherever the one
  rule set holds it to a list it may leave out, on every method for a nested object, and on a `POST`, a `PUT` or a
  `PATCH` under `as_written` for the top-level list.
- **A request that answered `422` now answers `200`:** a merge patch whose nested object leaves out a name the schema
  requires, outside an array. It is not a breaking change against the last release, since `0.2.0` let a merge patch body
  through unchecked.
- **A generated input DTO changes on the next `spec:build`:** a merge patch's nested objects take partial types, and a
  partial type shared by a merge patch and a `PATCH` or an optional body takes partial nested types for both, so a
  nested property of it may be `Optional` for that `PATCH` or optional body.
- **A schema or an inline property named like a nested partial type now stops the build,** as one named like a body's
  partial type does. The CHANGELOG lists it.
- **`toArray()` holds what was sent, and merging it into the stored resource is the controller's.** The package
  validates and types the patch and does not apply it. The demo's `changeEvent` shows the merge.
- **ADR 0026 keeps its wording, and its status line names the passage this record replaces.** Most of it still holds:
  the media type answers first, the key answers the rest, the mixed case, JSON Patch and `null`. This record replaces
  its passage on a nested object and the Consequences bullet on it.
