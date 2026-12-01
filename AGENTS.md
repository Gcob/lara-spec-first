---
title: Agent Guidance
audience: AI coding agents
covers: >
    The three-places rule (code, docs, tests) and the Workbench demonstration that follows it, day-to-day working rules
    for agents, the automated testing requirement, and code review priorities.
read_before: Making any change to this repository.
tags: [agents, workflow, testing, code-review, conventions, onboarding]
---

# AGENTS.md

> **In brief**
>
> - Every change lands in three places at once: code, documentation, and tests. A partial change is an unfinished one.
> - When a change can be shown working in the Workbench, showing it is part of finishing it.
> - The OpenAPI contract is the source of truth. Anything that makes PHP authoritative over it is going the wrong way.
> - Review in priority order, and check the three places before reading a line of logic.
> - Verify with `just check`: Pint, then Larastan, then Pest.

Guidance for AI coding agents working on `lara-spec-first`.

This package is **Spec-First**: the OpenAPI contract is the source of truth, and PHP follows from it. When a change
would make the code authoritative over the spec, it is going the wrong way.

Phase 1 shipped as `0.1.0`, `0.2.0` shipped the request side of [Phase 2](./README.md#phase-2-the-generated-pipeline)
(`FormRequest`s and input DTOs), `0.3.0` the response DTOs and the typed `routeAction`, and the rest of it is in flight.
It reads a specification file, refuses what it cannot serve, and generates the PHP that serves it: `spec:build` emits
the routes and one controller per operation, and the provider loads them at boot without opening a specification.
`x-controller` is read, so an operation that declares one gets a parent it may extend and a route that points at the
child once that class exists; an operation that declares none stays `final`. `spec:make` scaffolds that child on
request, for one operation, a `--tag` or `--all`, offers to write `x-controller` into the specification when it is
missing, and builds afterwards; the build itself never scaffolds, it names the invocation. `spec:doctor` reports what
the package will honor, what it will not, and the routing table that results, read-only always and asserted to be.
Validation is built: `spec:build` emits one `FormRequest` per operation that states anything about its input and
declares it as `routeAction`'s first parameter, with the whole mapping table applied and whatever no Laravel rule means
the same as named in the generated file's own findings rather than dropped. It also emits one input DTO pair per request
body, `NewUserInputDto` and `NewUserPartialInputDto`, and the request returns the one its method reads from `dto()`. It
also emits one response DTO per documented response shape (`UserDto`, never `UserInputDto`), and the generated
controller's findings name the DTO of each status. No factory is generated yet, and `routeAction` returns the DTO of the
success statuses (`mixed` where none has one), while the generated parent's `callAction()` sends the status the contract
declares through the shipped `SuccessStatus`, so a child never has to. The
[project board](https://github.com/users/Gcob/projects/1) is the authoritative list of what exists and what is in
flight, and `gh issue list --repo Gcob/lara-spec-first` reads it from a session. An open card is work that is not done,
which a checked box in a file could only claim as accurately as somebody remembered to edit it.

Verify your work with `just check` (or `composer check`): Pint, Larastan, then Pest.

**Read [`docs/project/stack.md`](./docs/project/stack.md) before touching dependencies, version constraints, or CI
config.** It holds every technology choice, its status, and the reasoning behind it.

## Every change lands in three places

Code, documentation, and tests move together. A change is not finished when the code works. It is finished when all
three are updated, in the same commit. **And when a change can be shown working in the Workbench, that is a fourth
place**, see [below](#and-the-workbench-where-it-shows).

| Place             | What it answers                       | Rule                                                                                                                                  |
| ----------------- | ------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| **Code**          | What the package does.                | The behavior itself.                                                                                                                  |
| **Documentation** | What it is _supposed_ to do, and why. | Docs follow the code. Never let the two contradict, see [`docs/contributing/documentation.md`](./docs/contributing/documentation.md). |
| **Tests**         | Proof that it actually does it.       | Tests follow the code. New behavior means new tests, see [below](#automated-tests-are-required).                                      |

Yes, this is three times the surface area for a single behavior change. That cost is deliberate, and it is small in
practice: writing tests and documentation is exactly the kind of work an agent does quickly and well. What it buys is
worth far more than the keystrokes:

- **Guard rails.** Tests catch the regression a reviewer would have skimmed past. Docs catch the design drift a test
  cannot see. Neither is redundant with the other.
- **Onboarding.** The next agent or contributor learns intent from the docs and behavior from the tests, without reading
  the whole codebase first. In a repository worked on largely by AI, this is the memory, and nothing else carries
  context between sessions.
- **Regression safety.** Every behavior that is documented and tested is a behavior that cannot quietly disappear in a
  later refactor.

Two rules keep this from eroding:

- **Never trade one place for the others.** Do not ship code with "docs to follow" or "tests to follow". A partial
  change is an unfinished change, not a fast one.
- **If a change genuinely needs no doc or test update, say so and say why.** A pure rename with no behavioral effect is
  a fair exemption. Silence is not: an unexplained gap reads as an oversight.

### And the Workbench, where it shows

`workbench/` is a real Laravel application with this package installed, served by `composer serve`. **When a change can
be demonstrated there, demonstrating it is part of finishing the change**, not a nice-to-have, and not something to
leave for later.

The reason is that it is the closest thing this repository has to end-to-end. A unit test proves a class behaves; a
feature test proves the package behaves inside a booted framework; the Workbench is the only place where a contract
becomes a route that a browser actually reaches, through the same Composer autoloader, the same service provider
discovery and the same request lifecycle a consumer will have. **Several defects in this package have only ever been
visible there**: a docblock a consumer's formatter would rewrite, a
[generated tree](./docs/guide/glossary.md#generated-tree) landing where nothing is committed, a path that resolves
differently than it reads.

Concretely, for a change that adds or alters behavior a consumer can observe:

- **Put whatever the feature needs into `workbench/`.** Its _inputs_ are committed and its _outputs_ are not, the same
  split any project makes: `workbench/app/Http/Generated` is gitignored and `composer build` regenerates it. The
  contract lives in
  [`workbench/openapi.yaml`](https://github.com/Gcob/lara-spec-first/blob/main/workbench/openapi.yaml), and it is
  written to be read: every operation in it exists to make one behaviour visible in the generated output rather than
  only in an assertion.
- **Run it, and look at what came out.** Not "the tests pass". Open the generated files and read them, hit the routes
  and read the responses. A test asserts what you thought to assert; the output shows what you did not.
- **Say what you ran and what you saw.** A claim that something works end to end is only worth the command behind it.

Two traps worth knowing before you go in:

- **`base_path()` is not `workbench/`.** With `laravel: '@testbench'`, the application root is the Testbench skeleton
  under `vendor/`, so a default relative path resolves somewhere nothing is committed and `composer clear` wipes it.
  [`workbench/config/lara-spec-first.php`](https://github.com/Gcob/lara-spec-first/blob/main/workbench/config/lara-spec-first.php)
  is where that is corrected: an ordinary config file, computing its paths from `__DIR__`, loaded because
  `workbench.discovers.config` says so in `testbench.yaml`. It names only the keys the Workbench has to differ on: it is
  also read by the fresh application `php artisan route:cache` boots, so anything it changes changes what the package's
  own tests measure.
- **The Workbench is not a substitute for a test.** What you learn there earns a test; it does not replace one. A
  behavior only the Workbench covers is a behavior nothing will catch when it regresses.

## Working notes for agents

- **A rule in this repository is contested by building what it discourages, never by arguing against it.** Produce the
  artifact the rule would have prevented, look at it, and report what looking changed. The rule stands until somebody
  has done that, and a failed attempt usually measures the attempt rather than the rule. See
  [`documentation.md`](./docs/contributing/documentation.md#a-rule-here-is-contested-by-building-not-by-arguing).
- **Do not invent stack decisions.** If a row in [`docs/project/stack.md`](./docs/project/stack.md) says `Undecided` or
  `Planned`, surface the choice to the user rather than silently picking one and writing it into config.
- **A decision that [earns an ADR](./docs/project/decisions/index.md#an-adr-is-for-what-a-newcomer-needs) gets it in the
  same pull request.** Link it from the topic file that states the rule.
- **Docker is a convenience, not the source of truth.** Any command runnable via Docker must be runnable natively
  through the same Composer script.
- **Public API is expensive to change.** Once the package is published, class names, config keys, and Artisan command
  signatures become a compatibility contract. Flag such changes explicitly.
- **Never format by hand; run the tool.** Do not rewrap prose, realign table columns, or count line widths yourself: it
  is slow, and the next command overwrites it anyway. Run `just format-md` after editing Markdown and `just format`
  after editing PHP, which also reflows docblock prose to 120 columns through `scripts/format-docblocks.php`. A cramped
  `@param` (under 40 columns left for its description) is a warning of that script, never an error;
  `just docblock-report` lists them. In Claude Code, a `PostToolUse` hook (`.claude/settings.json`) runs the formatters
  on each file right after an `Edit` or `Write`, so a file that changed under you is not a surprise: do not re-wrap it.
  The settings live in `.editorconfig`, `.prettierrc.json` and `pint.json`; the recipes are in the `justfile`. Same for
  reviews: formatting is not a finding.
- **Let the docs build find your dead links.** Moving or renaming a document breaks every link into it.
  `just docs-build` fails on the first one and names the file, which is faster and more complete than grepping for the
  old path.
- **A change that moves a design moves the diagram that draws it.** `just diagrams-check` compares an SVG to its
  PlantUML source and never to the page around it, so an image describing an older design stays green. Nothing but
  review catches that one, see
  [the diagram rules](./docs/contributing/documentation.md#a-diagram-is-built-not-embedded).
- **The code may already name what you are about to work out.** A `TODO (#N)` in the code, or an `**Open (#N):**` in a
  document, marks work that is known, tracked and deliberately deferred, left at the line where it matters. Read it
  before deriving the same conclusion from four documents, and leave one yourself when you notice work belonging to
  another card. `gh issue view <n> --repo Gcob/lara-spec-first` resolves the number. The rule and the limit that keeps
  it from becoming noise are in [`CONTRIBUTING.md`](./CONTRIBUTING.md#deferred-work-leaves-a-marker).
- **Do not offer to open a card for work you could finish right now.** Something small and clearly worth doing that
  turns up while a card is open is done inside that card, in its own commit, and filing it instead throws away the
  context that made it cheap. Offer a card only when the work does not finish in this session, needs a decision that is
  not yours to make, or touches a migration or the published contract. Whether the branch then ships as one pull request
  or several is decided once, when the pull request is opened, and the reasoning for all of it is in
  [`card-management.md`](./docs/contributing/card-management.md#work-that-overflows-a-card-is-done-inside-it).
- **To see what is in flight and what comes next, run `just status`.** It prints the cards `In review` and `In Progress`
  with their pull requests and CI, the `Todo` queue in `Order`, and the next release, read-only through `gh` and git.
  The board's fields and what the command prints are in
  [`card-management.md`](./docs/contributing/card-management.md#what-just-status-prints).
- **Before coding a card, read its lot card.** A card does not name it: the board does, as the one item of `Kind` `Lot`
  carrying the card's `Lot`. `just card-context <n>` prints the card and then that lot card, read-only through `gh`.
    - **No `Lot`, on a gate or a breaking-change card:** it prints the card alone, and the card is enough. Those phases
      belong to no lot by design.
    - **Exactly one lot card found:** it prints both. The lot card's `Decisions` and `Where to look` hold for this card
      too.
    - **The number is a lot card itself:** it prints it alone.
    - **Anything else**, a card with no `Lot` in any other phase, or a lot with zero lot cards or more than one: it
      fails and prints nothing. Stop and hand it back. Never guess which lot card applies, or work without one.

    **No access to the board means the same stop.** The command needs `gh` signed in with the `project` scope, which a
    cloud session or CI usually does not have. Without it, a card that has a lot cannot be started: hand it back rather
    than reading the card alone. That is deliberate, since any other way to find the lot card would be a guess.

    Where this sits in the path from a sketch to a card you can take is in
    [`card-management.md`](./docs/contributing/card-management.md#from-a-sketch-to-a-card-an-agent-can-take).

- **Before coding a card, check it against the tree.** Its `Decisions` are settled and its `Where to look` points at
  what it leans on, but both were written before other cards merged. Read them, check that they still hold in the code
  as it stands, and if a decision no longer does, stop and hand it back rather than deciding it again yourself. Why, in
  [`card-management.md`](./docs/contributing/card-management.md#a-todo-card-has-nothing-left-open).
- **A card's scope growing is not a problem to report.** A card is a hypothesis written before anybody opened the code.
  If its title is still true, adjust the body and carry on; if it is not, say so, because the card now describes work
  nobody is doing. What belongs in the pull request description is why the original plan was wrong, not a list of what
  else got touched, which the diff already carries.
- **Branch names read `{type}/{card}/{context}`**, for example `docs/28/point-agents-at-the-board`. The middle segment
  is the card number, which is what links the branch, the pull request and the board without anybody typing the link.
  The types are in [`CONTRIBUTING.md`](./CONTRIBUTING.md#branch-names), and they are deliberately not the Conventional
  Commit types: a `feature/` branch carries `feat:` commits.
- **Commit messages follow [Conventional Commits](https://www.conventionalcommits.org/)**, see `CONTRIBUTING.md`.
- **No borrowed enthusiasm, and no preamble.** An adjective that asks the reader to be impressed, `robust`, `seamless`
  or `powerful`, is cut and replaced by the fact that produced it, and a sentence that addresses the reader before it
  starts is deleted. This is the failure mode a generated draft has by default, so it is the one to reread your own
  output for. The rule and its example are in
  [`documentation.md`](./docs/contributing/documentation.md#an-adjective-must-do-work).
- **No emojis in documentation.**

## Automated tests are required

Tests follow the code exactly as documentation does. They are the third of the
[three places](#every-change-lands-in-three-places) every change must land.

A change that alters behavior and ships without tests is not complete, and "too small to test" is not an accepted
reason: small changes are precisely the ones that regress unnoticed. In review, check the diff against the test suite
the same way you check it against the docs: behavior with no test covering it is a finding.

| Level       | Scope                                                                | Notes                                                                                                                                                     |
| ----------- | -------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Unit        | A single class in isolation: parsing, name resolution, path mapping. | Fast, no framework boot. Should be the bulk of the suite.                                                                                                 |
| Feature     | The package running inside a real Laravel application.               | Booted through the package test harness. Covers routing, controllers, mocks.                                                                              |
| Contract    | Live responses validated against the OpenAPI spec.                   | The signature test type of a Spec-First package. Guards the core promise.                                                                                 |
| Regression  | A test reproducing a reported bug.                                   | Must fail before the fix and pass after it.                                                                                                               |
| Conformance | The reading engine against a partitioned input space.                | `tests/Conformance/`. Organized by equivalence class rather than by example, so coverage can be argued. Every parser defect found earns a permanent case. |

Expectations:

- **Cover both OpenAPI versions.** Keep fixtures for 3.0.x and 3.1.x, since supporting both is a stated guarantee of the
  package.
- **Test the failure paths.** Invalid specs, unresolved `$ref`, missing controllers, responses that do not match the
  contract. A parser is judged on what it correctly rejects.
- **Never weaken a test to make it pass.** Do not delete assertions, skip cases, or loosen a matcher to turn CI green.
  If a test is genuinely wrong, say so and explain why before changing it.
- **Tests run identically in Docker and natively**, behind the same Composer script.

## Code review

Review in this order. The list is a priority ranking, not a checklist to run in parallel. An incomplete change is not
worth reviewing for style.

1. **The three places, and this is the first thing you check, before reading a line of logic.** Did the change land in
   code, documentation, _and_ tests? And where the change is something a consumer could observe, was it
   [shown working in the Workbench](#and-the-workbench-where-it-shows)? A behavior change missing its docs or its tests
   is an **incomplete change**, and you report it as such. Do not treat it as a minor follow-up, do not offer to "add
   them later", and do not approve the change on the grounds that the code itself is correct. This is the
   highest-severity category of finding in this repository.
2. **Direction of truth.** Does the change keep the OpenAPI spec authoritative over the code? Anything that makes PHP
   the source of truth is a design defect, however well written. A generated rule is never looser than the contract
   (accepting what it refuses) and never stricter (refusing what it accepts), unless matching it exactly would be far
   too complex in Laravel, and then the generated file says so in a finding. A looser rule is a defect, whether or not a
   card is open for it, and so is a stricter rule with no finding. The reasoning is in
   [ADR 0024](./docs/project/decisions/0024-hold-rules-and-report-every-gap.md).
3. **Correctness.** Logic, edge cases, failure paths, `$ref` resolution, behavior across OpenAPI 3.0 and 3.1.
4. **Stack compliance.** No syntax newer than PHP 8.3 in `src/`. No dependency or version constraint that contradicts
   [`docs/project/stack.md`](./docs/project/stack.md), and no choice invented for a row still marked `Planned` or
   `Undecided`.
5. **Compatibility surface.** Class names, config keys, and Artisan command signatures are a public contract once
   published. Flag anything that would force a major version bump.
6. **Documentation placement.** Does the new prose live in the file that owns the topic, or was it appended somewhere
   convenient and duplicated? See [one topic, one file](./docs/contributing/documentation.md#one-topic-one-file).
7. **Reuse and simplification.** Last, and only once the above are clean.

How to report:

- **Name the file and the line.** "The docs should probably be updated" is not a finding; "`README.md:34` states PHP 8.2
  but `composer.json:12` now requires `^8.3`" is.
- **Say which side is wrong.** A doc/code contradiction has a correct resolution, so work out which one it is rather
  than reporting the mismatch and leaving it to the author.
- **Never propose weakening a test** to resolve a failure. If a test is genuinely wrong, argue why.
- **An explained exemption is acceptable.** If the author states that a change needs no doc or test update and the
  reason holds, accept it. An unexplained gap is a finding.

## Where to look

Two documents govern most of what you will need. Read the one that owns your subject rather than guessing:

- [`docs/contributing/documentation.md`](./docs/contributing/documentation.md) — how documentation is written and
  organized, the front matter schema, the tag vocabulary, and the **inventory of every document in the repository **.
  Start there when you need to find something.
- [`docs/contributing/card-management.md`](./docs/contributing/card-management.md) — what makes a card the right size,
  the board's fields, and what this project declines to use. Read it before opening a card or splitting one.
- [`docs/contributing/releasing.md`](./docs/contributing/releasing.md) — how a version is cut: `just release-prep` for
  the release pull request, and why only the maintainer tags. Read it before touching a release, and never run
  `just release --publish`.
- [`docs/project/stack.md`](./docs/project/stack.md) — every technology choice, its status, and its reasoning.
- [`docs/guide/openapi-support.md`](./docs/guide/openapi-support.md) — what the package honors of the specification and
  what it does not, and why. Read it before writing anything that reads a spec.
- [`docs/guide/code-generation/index.md`](./docs/guide/code-generation/index.md) — the build, and the rule that
  generated code and human code never share a file. Read it before writing anything that emits PHP.
- [`docs/guide/glossary.md`](./docs/guide/glossary.md) — every term this set coined, in one clause each, with a link to
  the section that owns it. Read a row when a word means nothing to you; read the section it points at before you rely
  on the word.

Eight more documents own one subject each, and each says in its `read_before` when to open it:
[`docs/guide/doctor.md`](./docs/guide/doctor.md) (what the package reports),
[`docs/guide/remote-references.md`](./docs/guide/remote-references.md) (`$ref` over the network),
[`docs/guide/lifecycle.md`](./docs/guide/lifecycle.md) (how strong a promise an operation carries),
[`docs/guide/security.md`](./docs/guide/security.md) (how `security` becomes an authorization check),
[`docs/guide/drivers.md`](./docs/guide/drivers.md) (the extension mechanism for everything OpenAPI never standardized),
[`docs/guide/rate-limiting.md`](./docs/guide/rate-limiting.md) (reading a limit neither OpenAPI nor the community
standardized), [`docs/guide/pagination.md`](./docs/guide/pagination.md) (the same problem, for pages),
[`docs/guide/controllers.md`](./docs/guide/controllers.md) (what answers an operation, and how much of it is generated).

Documents are tagged in their front matter, so you can find everything touching a subject without opening files:

```bash
grep -rl 'tags:.*testing' --include='*.md' .
```
