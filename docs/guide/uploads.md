---
title: File Uploads
audience: Users
covers: >
    What the package does with a `multipart/form-data` body and what it refuses to decide about it: why one operation
    declares one body media type and what two of them cost, which part of a schema says a property is a file in 3.0 and
    in 3.1, which Laravel rules a part becomes and the two no contract can ask for, why nothing is stored until a
    project configures a disk, the trait that decides what lands in the column and why it is a trait with no interface
    beside it, why an upload is not a driver, and what a base64 part inside a JSON body gets instead.
read_before: >
    Changing how the `FormRequest` emitter reads a multipart body, or implementing the storage seam a generated CRUD
    default calls.
tags: [openapi, code-generation, laravel, decisions, scope]
---

# File Uploads

> **In brief**
>
> - **The rules half is built; storing is not.** A multipart part the schema calls a file becomes `file`, `mimetypes`
>   and a size in kilobytes. Nothing stores anything yet: that half is the design Phase 2 will follow.
> - A part is a file when the schema says so, in either OpenAPI spelling, **and the body is `multipart/form-data`
>   alone**. In a JSON body it is a string.
> - One operation declares one body media type. Two of them, carrying different shapes, is a build error naming both.
> - Nothing stores anything until a project configures a disk. Until it does, an upload operation answers `501`.
> - This is not a driver, and the reason is that OpenAPI already names an upload the same way in every specification.

An upload is the one body shape where the contract stops short of what the code has to decide. The specification says a
part is a file and what it may contain; it never says where the file goes. This document owns both halves: what the
build does with the part, and what it deliberately leaves to the project.

> **Part of this is behavior and part of it is design.** The rules a file part becomes are built and
> [pinned by execution tests](https://github.com/Gcob/lara-spec-first/blob/main/tests/Feature/Generation/GeneratedRequestTest.php).
> No configuration key names a disk and nothing stores a file: from
> [Storing is configured, never guessed](#storing-is-configured-never-guessed) on, this is the design
> [Phase 2](../../README.md#phase-2-the-generated-pipeline) will follow, alongside
> [request validation](./code-generation/request-validation.md) and the
> [CRUD defaults](./controllers.md#x-model-turns-on-the-model-layer) it attaches to. Items marked `Open` are undecided,
> and the number beside one links to the card that settles it.

## One operation, one media type

**A request body declares one media type, and an operation declaring two different shapes in two media types the package
reads is a build error naming both.** Not a precedence rule, and not a media type this package picked for everybody.

The reason is the rule set. One operation generates one `rules()`, and
[nothing rewrites it per request](./code-generation/request-validation.md#nothing-rewrites-the-rule-set), so two read
media types carrying two schemas is two rule sets the generated class cannot both hold. Reading one and reporting the
other would serve half the contract under a `200`, which is the outcome [rule 2](./openapi-support.md#the-four-rules)
exists against, and it is why the build refuses them. The refusal has the same shape as
[a field named twice](./code-generation/request-validation.md#a-name-declared-twice-is-refused).

**One exception: a merge patch over another schema than the media type beside it.** The build does not refuse it. It
reads the other media type, leaves the merge patch unread and reports it, and the other media type's rules judge a merge
patch body. That costs in both directions: a `title` that the merge patch's schema lets be `null` answers `422` when the
other schema says `string`, and a keyword only the merge patch's schema states is not applied (its `maxLength: 3` lets
`"abcdef"` through with a `200`). `spec:doctor` counts the operation, and the changelog lists it under `Known limits`.
Describe both media types with one schema to have them judged alike.

**Two media types pointing at one schema are not a conflict.** `application/json` and
`application/x-www-form-urlencoded` over the same `$ref` produce one rule set that serves both, because the generated
request reads the body of either the same way. What the build refuses is two shapes, not two spellings of one.

**And the media type stays the author's choice, not ours.** Refusing everything but `application/json` would be this
package deciding an API's wire format, and it would push every upload through base64, which is
[the worse path in PHP](#a-base64-part-is-a-string). `multipart/form-data` is what Laravel's whole file stack is built
for, so the package meets the contract where the framework already is.

## The schema names the file part

**Either OpenAPI spelling names one, and they normalize to one notion.** `format: binary` in 3.0, `contentMediaType` in
3.1, which dropped `format: binary` with the rest of JSON Schema 2020-12's format vocabulary. **A 3.1 document that
still writes `type: string` and `format: binary` is read as a file part too**, because that is what many generators emit
for an upload whatever version they declare, and reading it as a string would answer 422 to every upload. A
`contentEncoding` beside either spelling says the text is the file carried as a string, so it is not one. That
difference lives behind [the version strategy](./openapi-support.md#handling-30-and-31) like every other, and a schema
reaching a generator carries neither spelling: it carries
[one file-part flag](./openapi-support.md#the-normal-form-a-schema-takes). It is the one place a keyword
[the parser hands back raw](./openapi-support.md#schemas) has to be read rather than ignored.

**What a part becomes:**

| The contract states                            | Laravel rule                                                                                                                                                           |
| ---------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `format: binary`, or `contentMediaType`        | `file`, in a body that is `multipart/form-data` alone                                                                                                                  |
| `contentMediaType`                             | `mimetypes:` with the declared type, `image/*` included, since Laravel matches a wildcard, except a text type                                                          |
| `encoding.<part>.contentType`                  | `mimetypes:` with each type of the list, ahead of `contentMediaType`, except `application/octet-stream`, `*/*` or a text type                                          |
| `maxLength` on a binary part                   | `max:` in kilobytes, the contract's bytes over 1024, as the exact decimal                                                                                              |
| The part is in the body root's `required` list | `required` beside the file rules, `present` when the schema says the property may be `null`, and `present_with` naming the other keys when the body itself is optional |
| The part is not in it                          | `sometimes`, and nothing about `null` unless the schema itself says the property is nullable                                                                           |
| `items` whose schema is a binary part          | The file rules under `part.*`, plus `min` and `max` from `minItems` and `maxItems`                                                                                     |

**An optional body is "all or none" for its file parts too.** Once any part is sent, `present_with` asks for the
required file part's key, and `file` refuses the `null` an empty upload slot becomes, so a form posted with its file
input left empty answers 422 rather than reaching the controller with no file.

**`encoding.<part>.contentType` replaces `contentMediaType` for the types.** OpenAPI lets a multipart body state the
types of a part beside the schema, and for 3.0 that is the only place it can, since 3.0 has no `contentMediaType`. The
contract carries the string as written, and the rule set reads it for a file part: the list is split on commas, each
entry is cut at its `;` and lower-cased, a duplicate is dropped, and what is left is the part's `mimetypes:`, wildcards
(`image/*`) kept. `image/png, image/jpeg` is `mimetypes:image/png,image/jpeg`. It wins even when it is looser than
`contentMediaType`, with no finding: it is the one the contract puts nearest the part, and the author who wrote both
meant the one that wins. A `contentType` that is empty once cleaned counts as not written, so `contentMediaType`
applies.

**What `encoding` never does is make a part a file.** `format: binary` or `contentMediaType` still does that, so the
input DTO and the rest of the generated tree read the part as before. It is read on the top-level parts of the body, and
on `part.*` for an array of files; a part nested inside an object has no `encoding` of its own in OpenAPI, so there is
nothing to read. It narrows a part under `multipart/form-data` alone. Under `application/x-www-form-urlencoded`, the
other media type OpenAPI gives it to, a part is a string and a `contentType` is only reported (below), and an `encoding`
beside `application/json` is ignored without a word. A part written under both multipart and form-encoded, in a body
that declares both, is not a file either: the two lists are read as one, multipart's first, and it is reported unless
every type written is the part's default. Only `contentType` is read: `headers`, `style`, `explode` and `allowReserved`
are not.

**A type that would make the rule stricter than the contract, or cannot be enforced, adds no `mimetypes`.** One
`application/octet-stream` or `*/*` anywhere in the list means "any bytes", so the whole list adds nothing (the
paragraph on "any bytes" below gives the reason). A text type adds none either, the generated file says so, and the
doctor names `encoding` as not enforced, as it does for a text `contentMediaType` (the paragraph on text types below
gives the reason). The rest of the list is not kept with the text entry dropped, since that would refuse the CSV the
contract accepts.

**An `encoding` the request cannot act on is reported, never dropped quietly.** A part the body does not declare under
`properties` (`meta.doc` for a property nested in `meta`, which has no `encoding` of its own) is a fault in the
document: the generated file says so, nothing is read from it, and `spec:doctor` reports it as a document fault, with
the operation as its position, and exits `1`. A `contentType` on a part that is not read as a file (a string, a number,
an object, a list of tags, or any part of a body that is JSON or form-encoded too, where a file part is a string) leaves
a finding in the generated file, and the doctor names `encoding` among what is not enforced. A `contentType` that is not
a string (a YAML list is the usual slip, since the specification says one comma-separated string) is a fault in the
document too, with the same two answers: the generated file says so and the doctor exits `1`, nothing is read from it,
and the part keeps what `contentMediaType` says. Both are the document's to fix because the request is looser than the
contract for them, which a green doctor must never mean. **The one exception is the default:** a `contentType` whose
every type is the one the document's own version gives that part when it writes none says nothing the contract had not,
so it adds no finding and exits no differently from a contract that wrote nothing. An object's default is
`application/json`, an array's is its items', and a part with no `type` is `application/octet-stream`. The four other
kinds of part differ by version:

| Part                               | 3.0.x                      | 3.1.x        |
| ---------------------------------- | -------------------------- | ------------ |
| A file part written `type: string` | `application/octet-stream` | `text/plain` |
| A `format: byte` string, no file   | `application/octet-stream` | both         |
| Any other string, no file          | `text/plain`               | both         |
| A number, an integer, a boolean    | `text/plain`               | `text/plain` |

Each minor is read by its latest patch text, since a patch corrects the text of its minor: 3.0.x as 3.0.4, and 3.1.x as
3.1.1, so a 3.1.0 document gets 3.1.1's defaults (the reasoning is in
[ADR 0005](../project/decisions/0005-read-default-content-type-by-latest-patch.md)). 3.1.1 reads a `type: string` file
part as `text/plain` whatever its `contentMediaType` says. In a body that is `multipart/form-data` alone, a file part's
`contentType` is read as the file types it accepts and not compared with a default, so on a 3.1 `type: string` file part
`text/plain` is reported there and not in a form-encoded or mixed body, and `application/octet-stream` the other way
round (there it means any bytes). **A 3.1 string holds both types until
[#146](https://github.com/Gcob/lara-spec-first/issues/146)** (`both` above): 3.1.1 gives a string with a
`contentEncoding` `application/octet-stream`, and a plain one `text/plain`, and the schema does not carry
`contentEncoding` yet, so the two cannot be told apart. Neither type is reported on a 3.1 string, whichever it writes.

**A file is a file only in a body that is `multipart/form-data` alone.** JSON carries no files, so a `format: binary`
property in a JSON or form-encoded body is a string like any other, and the rule set says it states a keyword nothing
enforces. The same goes when one schema is declared under `multipart/form-data` **and** another read media type: one
rule set cannot hold both a `file` and the string a JSON body sends, and `file` would refuse every valid JSON request,
so the part is read as a string and the body's findings say why. A contract that needs both is two operations.

**One schema sent both ways is refused when it has a file part.** A part is an `UploadedFile` in the multipart operation
and a string in the other, so the one input DTO that schema names cannot serve both: the build stops and names where the
schema is written. The fix is a schema of its own for the multipart operation. A schema with no file part in it is not
affected, since nothing in its DTO depends on the media type.

**`application/octet-stream` and `*/*` mean "any bytes", so they add no `mimetypes`.** `mimetypes` inspects the file's
real type, and matching `application/octet-stream` literally refuses a PNG: measured, not assumed. Emitting it would
turn a contract that restricts nothing into one that refuses every upload but an octet stream. A parameter on the type
(`image/png; charset=binary`) is not part of the type Laravel reads and is dropped, and the type is lower-cased.

**A text type adds no `mimetypes` either, and the generated file says so.** `mimetypes` compares the declared type with
the one libmagic sniffs from the content, and a text file never sniffs as the type the contract names. Measured on
libmagic 5.41 with real files, which a faked upload cannot show since `UploadedFile::fake()` reports the type it is
given: a CSV, a Markdown file and a YAML file are `text/plain`, an XML file is `text/xml` where the contract says
`application/xml`, and a JSON file is `application/json` on this version and `text/plain` on older ones. So `text/csv`
and every other named text type, `application/json`, `application/xml`, `application/yaml`, `application/x-yaml` and any
`+json` or `+xml` suffix type (`image/svg+xml` excepted, which sniffs as itself) get no rule, and the file part's
findings name the type. A binary type (`image/png`, `application/pdf`, `application/zip`) sniffs as itself and keeps its
rule. **`text/*` keeps its rule too:** Laravel matches a wildcard on the first half of the sniffed type, so
`mimetypes:text/*` holds for the `text/plain` and the `text/xml` a real text file sniffs as.

**Presence is read the same way as for any other property, with one difference in the name.** The body root's `required`
list decides it, and a required file part is `required` where a required string is `present`: Laravel's `required` is
the rule that means "a file was sent", and it refuses the empty slot a form submits with no file chosen. A nullable part
keeps `present`. So
[a partial update empties that list](./code-generation/request-validation.md#a-partial-update-empties-the-required-list)
for a file part exactly as it does for a string, and the DTO's third state is what carries "the client sent no avatar".
Nullability stays the schema's own axis: a rule set that added `nullable` to every optional part would be
[conflating the two](./code-generation/request-validation.md#a-partial-update-takes-the-partial-type) and accepting an
explicit `null` the contract never allowed.

**`mimetypes:` and never `mimes:`, and the difference is what each one reads.** `mimetypes:image/png` inspects the
file's actual media type; `mimes:png` matches an extension against a table Laravel keeps. OpenAPI states media types, so
`mimetypes` is a translation and `mimes` would be a guess: the package would have to own a media-type-to-extension
table, pick one extension per type, and turn away a valid file whose name says nothing about its content. The wildcard
case is verified against the framework rather than assumed: `mimetypes:image/*` matches, because Laravel compares the
type's first segment plus `/*` beside the exact values.

**One Laravel behavior is stricter than the rule asks for, and it is the exception the never-stricter principle
allows.** [The principle](./code-generation/request-validation.md#every-constraint-maps-or-reports) is that a rule is
never stricter than the contract unless matching it exactly would be far too complex in Laravel, and then the generated
file says so in a finding. Here `mimetypes` refuses any upload whose client-side extension is in the framework's PHP
list unless `php` is one of the declared types, which is a security default rather than a bug. A contract declaring
`image/png` therefore refuses a real PNG named `avatar.php`, which it did not ask for, and no rule turns that off:
matching the contract would mean overriding a framework security default from a generated class, which is not something
a specification should be able to ask for. **Every request with a `mimetypes` rule names this once in its findings**,
and an execution test pins the refusal.

**The ceiling is exact, because Laravel's `max` takes a decimal.** It sizes a file in kilobytes and a contract states
bytes, and an earlier version of this page concluded that no rule could say 2500 bytes, so it rounded down. Measured
against the validator with real uploads, that was wrong: `max` compares with a `BigNumber`, so `max:2.44140625` accepts
a 2500-byte file and refuses one of 2501. A byte count over 1024 always has a finite decimal expansion, so every ceiling
is exact to the byte, one under a kilobyte included (`maxLength: 500` is `max:0.48828125`). Nothing is rounded and
nothing is reported.

A `maxLength` on a base64 string in a JSON body is a different thing: the part is a string there, and `max` counts its
characters, which is what the contract's `maxLength` counts for an encoded string.

**Two rules Laravel has and no contract can ask for:** `image` and `dimensions`. `image` is a looser
`mimetypes:image/*`, so emitting it beside the declared types adds a second answer rather than a stricter one, and
OpenAPI has no vocabulary for a pixel size at all. A contract needing either is describing something
[the rule set cannot carry](./code-generation/request-validation.md#every-constraint-maps-or-reports), and the doctor
says so rather than the build inventing it.

**A part's name is the one PHP delivers.** PHP rewrites a top-level name before Laravel sees it, in `$_FILES` as in the
form fields: a part named `my.file` arrives as `my_file`, and `up[load]` as `up => [load => ...]`. The part's rules are
keyed by what arrives, so they judge the upload and `dto()` reads it back under the name the contract writes. A body
that is also JSON keeps the rule for the contract's own name, which a form client's upload never reaches, as
[the request validation page](./code-generation/request-validation.md#one-rule-set-body-and-query) says.

**Several files are two rule keys, the array and its elements**, which is the dot notation the rest of the rule set
already uses:

```php
'photos' => ['present', 'array', 'list', 'min:1', 'max:5'],
'photos.*' => ['file', 'mimetypes:image/jpeg,image/png', 'max:2048'],
```

**Watch the two `max` in that example: they measure different things.** On the array it counts files, from `maxItems`;
on an element it counts kilobytes, from `maxLength`. It is one rule name and two units, because Laravel sizes a value by
what the value is, and it is the one place a reader of generated rules can misread a number.

**An empty part is not an absent one.** A client that submits a file field with nothing in it has sent something, so
`sometimes` does not skip the part and `file` refuses it: a 422 naming the part, which is the honest answer. Papering
over it with `nullable` would accept a payload the contract does not describe, and the contract is what the rule set
answers to.

**The validated part reaches the controller as an `UploadedFile`**, on the
[input DTO](./code-generation/request-validation.md#the-payload-arrives-as-a-dto) like every other property, because the
data the generated request validates carries the uploads as `Illuminate\Http\UploadedFile`, and `validated()` hands them
back with everything else.

## Storing is configured, never guessed

**No disk is configured by default, and until one is, an operation whose body carries a file part answers
[501](./code-generation/scaffolding.md#an-unimplemented-operation-answers-501).** Same shape as
[the allowed hosts a remote reference needs](./remote-references.md): the key exists, it is empty, and nothing happens
until a project says what it wants.

That is the honest default because a file is not a column. Which disk, which name, which visibility, whether a
conversion is queued, whether the column holds a path or the id of a row in somebody's media table: none of it is in the
contract, and a build that picked one would be inventing persistence rather than deriving it.

**Configured, the generated CRUD default stores the part and mass-assigns what came back:**

```php
// app/Http/Generated/Controllers/UpdateUserController.php
protected function update(User $user, UpdateUserPartialInputDto $data): UserDto
{
    $attributes = $data->toArray();

    if ($data->avatar instanceof UploadedFile) {
        $attributes['avatar'] = $this->storeUpload($data->avatar, 'avatar');
    }

    $user->update($attributes);

    return UserDtoFactory::from($user);
}
```

**The guard is emitted, not left to the reader.** An absent part is
[the DTO's third state](./code-generation/request-validation.md#an-absent-field-is-a-third-state), and that sentinel is
not an `UploadedFile`: handing it to `storeUpload()` would be a `TypeError` rather than "nothing was stored". So the
build writes the `instanceof` check, and what falls out of the third state is the outcome, not the safety. A `PATCH`
that sent no avatar leaves the file and the column alone because the call never happens.

**A required part on a create needs no guard, and the build does not write one.** The rule set already refused a request
without it, so the property is an `UploadedFile` by the time the method runs, and a check there would be dead code
implying a case the validator made impossible.

**Open ([#55](https://github.com/Gcob/lara-spec-first/issues/55)):** the key's name and what else sits in its block, a
default visibility among them. It joins the configuration blocks that are inert until Phase 2, and it is public API
surface under [rule 4](./openapi-support.md#the-four-rules) from the first release.

### The trait is the seam

**`storeUpload()` comes from a trait the generated controller uses, and overriding it is how a project decides what
lands in the column.** Its default stores the file on the configured disk and returns the path, which is the answer that
covers a plain `avatar` column and nothing more.

```php
// In the custom child. A different disk and a path per property.
protected function storeUpload(UploadedFile $file, string $property): mixed
{
    return $file->store("uploads/{$property}", 's3');
}
```

**What this seam cannot reach is the model**, and it is worth saying before somebody tries: `storeUpload()` receives the
file and the property name, nothing else. On a create there is no model yet, so a media library, which attaches a file
to a row, is not a `storeUpload()` override at all: it overrides
[the CRUD method](./controllers.md#writes-by-the-same-default), where the row exists and the file is on the DTO beside
it.

**A trait with no interface beside it, and the reason is a rule this package already applies.** An interface may only
declare what every implementation can sign, and
[a method receiving a bound value cannot be a contract](./controllers.md#an-interface-and-a-trait-beside-it): the file
arrives as an `UploadedFile`, the property name beside it, and the return type is whatever the project's column holds.
There is nothing narrow enough to declare, so the trait ships the default and nothing pretends to type the rest. It is
the same split as [`InteractsWithModel`](./controllers.md#an-interface-and-a-trait-beside-it), where the shared default
lives in the trait and stays the seam a project overrides most often.

### The doctor checks the column

**The property name is the column name, and that assumption is checked rather than trusted.** `storeUpload()`'s return
value is mass-assigned under the part's own name, so
[the mass-assignment comparison](./controllers.md#writes-by-the-same-default) covers it like every other field: a part
named `avatar` on a model whose `$fillable` has no `avatar` is a finding, reported by name, before anybody wonders why
the upload succeeded and the column stayed empty.

## An upload is not a driver

**[The driver test](./drivers.md#when-a-feature-needs-a-driver) is one question: is there a name that means the same
thing across specifications? For an upload there is, so the package matches it.** `multipart/form-data`,
`format: binary` and `contentMediaType` mean the same thing in every document that uses them, which is precisely the
case `drivers.md` says to match rather than to drive.

**The other half of the mechanism is missing too.** A driver answers where in the document a structure is declared, and
OpenAPI already answers that here. What is genuinely unsettled about an upload is what the application does with the
file, which is not a question about the document at all, and
[the driver mechanism is not a general plugin system](./drivers.md#what-this-document-does-not-cover).

**So the seam is a trait and a config key rather than a driver**, which is the shape this package already uses for
everything whose variability is in the application instead of in the contract. Naming it a driver would promise a
document-reading extension point that has nothing to read, and would put a class registration in front of a developer
who needs one method.

## A base64 part is a string

**A file carried inside a JSON body is a string, validated as one, and nothing decodes it.**
[`contentEncoding` is not acted on](./openapi-support.md#content), and a part is only a file in a
[multipart body](#the-schema-names-the-file-part), so `format: byte` or `contentEncoding: base64` in JSON gets the
string rules the schema states and no `file`, no `mimetypes`, no size in kilobytes.

**That is a position rather than a gap, and the cost of the alternative is what settles it.** Base64 inside JSON is a
third larger on the wire, and PHP holds the whole payload in memory to decode it where a multipart upload streams to a
temporary file the framework then hands over. `post_max_size` and the memory limit are what a large base64 body meets,
rather than `upload_max_filesize`. A contract whose API must stay JSON is free to carry one; what it gets from this
package is the string, and turning it into a file is the controller's.

## What this document does not cover

Three things a reader arrives here wanting, each owned elsewhere:

1. **How the rest of the rule set is built.** The merge of body and parameters, the `PUT` and `PATCH` difference and
   every other constraint's mapping are [`request-validation.md`](./code-generation/request-validation.md)'s, and this
   page adds only what a file part changes.
2. **What a CRUD default does with everything that is not a file.** Mass assignment, the seams around it and the `501`
   an operation answers before anybody implements it belong to
   [`controllers.md`](./controllers.md#writes-by-the-same-default).
3. **Serving a stored file back.** A response carrying a URL is a string in a response schema like any other, so it is
   [`response-dtos.md`](./code-generation/response-dtos.md)'s, and nothing here generates a download route.
