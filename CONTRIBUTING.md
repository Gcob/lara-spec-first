---
title: Contributing
audience: Contributors
covers: >
    Development environment (Docker and native), pre-pull-request checks, commit and pull request conventions, code of
    conduct, and the scope boundaries of the package.
read_before: Setting up the project locally or opening a pull request.
tags: [contributing, workflow, docker, testing, conventions, scope, onboarding]
---

# Contributing to lara-spec-first

> **In brief**
>
> - Docker is the recommended setup and needs nothing installed locally. `just` is the shortest path through it.
> - The Workbench is a real Laravel application with the package installed, served by `composer serve`.
> - Run `composer check` before opening a pull request: formatting, static analysis, then the suite.
> - Your code runs on PHP 8.3 through 8.5 and on Laravel 12 and 13, never on one of each pair only.
> - Commits follow Conventional Commits.

Thanks for taking an interest! This document explains how to set up the project, what we expect from a contribution, and
how changes get merged.

## Project status

`lara-spec-first` is young. Phase 1 shipped as `0.1.0`, `0.2.0` shipped the request side of
[Phase 2](./README.md#phase-2-the-generated-pipeline) (`FormRequest`s and input DTOs), `0.3.0` the response DTOs and the
typed `routeAction`, and the rest of it is in flight. The package is usable today, but its public API is not stable
before `1.0`: a minor release can break your build, and
[the installation section of the README](./README.md#installation) says how to pin a minor in the meantime. The tooling
below is in place and works today.

What is in flight and what comes next lives on the [project board](https://github.com/users/Gcob/projects/1), and
`just status` prints it from the checkout, with the next release.

Right now, the most valuable contribution is **design feedback**. Opening an issue to challenge an architectural
decision is worth more to us today than a pull request.

## Ways to contribute

- **Discuss the design.** Especially the Spec-First routing model and the Generated vs. Extended controller pattern.
  Early input shapes the API while it is still cheap to change.
- **Report bugs.** Include your PHP version, Laravel version, and a minimal OpenAPI spec that reproduces the problem. A
  failing spec is worth a thousand words.
- **Improve documentation.** Unclear docs are bugs.
- **Submit code.** See below.

For anything non-trivial, **open an issue before writing code.** It saves you from building something we have to turn
down for reasons that were not visible from the outside.

## Development environment

**Docker is provided, not required.** You do not need PHP or Composer installed to work on this package.

### With Docker (recommended, zero local setup)

```bash
git clone git@github.com:Gcob/lara-spec-first.git
cd lara-spec-first

docker compose run --rm php composer install
docker compose run --rm php composer test
```

### With Docker and `just` (shortest)

If you have [`just`](https://github.com/casey/just), the `justfile` wraps the commands above:

```bash
just install
just test
just check
just            # list every recipe
```

**Read the `justfile` before running a recipe from a branch you did not write.** It executes shell commands, and so do
`composer.json` scripts, the `Dockerfile` and `compose.yaml`. The file carries a security note explaining what to look
for.

### Natively (if you already have PHP and Composer)

```bash
composer install
composer test
```

`composer test` sets the PHP settings the suite needs (512M of memory, assertions on). A run through `vendor/bin/pest`
on a PHP whose `php.ini` turns assertions off fails `SuiteSettingsTest` on purpose, so run the suite through Composer.

All three paths are first-class. Docker and `just` are thin wrappers that invoke the **exact same Composer scripts**,
and neither carries logic of its own. Our CI runs the suite _without_ Docker, across a matrix of PHP and Laravel
versions, so the native path is guaranteed to keep working.

## The Workbench application

`workbench/` holds a real Laravel application with this package already loaded, provided by `orchestra/workbench`. It is
how you exercise the package by hand, the thing you would otherwise need a separate Laravel project for.

```bash
just serve
# or
composer serve
```

Then open <http://localhost:13100>. Set `SERVE_PORT` if that port is taken.

- Add routes to try out in `workbench/routes/web.php`.
- `composer build` (or `just build-workbench`) rebuilds its assets, sqlite database and migrations.
- The skeleton is committed, so every contributor gets the same development application. Only its runtime output
  (storage, published assets, the sqlite file) is ignored.

The Pest suite stays the fast feedback loop; Workbench is for the things a test cannot show you.

### Artisan, inside it

A package has no `artisan` binary of its own. Testbench provides one, and it boots this same Workbench application with
the package loaded, so it is where `spec:build`, `spec:make`, `route:list` and `config:show` all run:

```bash
just artisan route:list        # in the container
just artisan spec:build
just artisan                   # every available command
just tinker                    # interactive PHP, inside the booted application
# or, natively
composer artisan -- route:list
```

Two more recipes hand you the container itself rather than a project command, which is why they wrap no Composer script:
`just php -v` runs the container's interpreter, and `just shell` opens a shell in it. Working natively you already have
both.

### The contract it serves

`workbench/openapi.yaml` is the specification this application runs on, and it is written to be read: every operation in
it exists to make one behaviour visible in the generated output rather than only in an assertion. Document order, a
derived class name, a deprecation with a sunset date, a declared security requirement the build does not enforce yet.

```bash
composer serve                 # builds the tree, then serves
composer artisan -- spec:build # or rebuild on its own, after editing the contract
```

Then try `GET /users/me` or `POST /posts`: both answer `501`, naming the operation and the `spec:make` command that
would implement it. Nothing implements them yet, and that is the honest answer while the contract describes an endpoint
and no code does.

`GET /users/42` answers `200`, because it is the one operation with a custom controller behind it,
`workbench/app/Http/Controllers/Users/ShowUserController.php`, extending the parent the build generated for it. Delete
that file and rebuild, and the route falls back to the generated parent and the `501` comes back.

`GET /posts` is the same seam one step earlier: `workbench/app/Http/Controllers/Posts/ListPostsController.php` is what
`spec:make listPosts` wrote, untouched. It answers `501` because the one line in it calls the parent, so the pair is
visible side by side: the difference between an operation that answers and one that does not is a line in a file you
own.

**`workbench/app/Http/Generated` is gitignored**, for the same reason any project ignores its build output, and because
this application exists to model a real consumer one, so it is configured the way one would be. The contract is
committed; what the contract produces is not.
[`.gitignore` decides](./docs/guide/code-generation/index.md#which-generated-code-is-committed), and the cost of
ignoring it is the `composer install` bargain the
[two layers](./docs/guide/code-generation/index.md#an-interface-and-an-abstract-class) section already accepts: a fresh
clone serves nothing until the build has run once.

Which is why the build is a step of `composer build` rather than something to remember. See `workbench.build` in
`testbench.yaml`. That is also the workflow a consumer has: `spec:build` belongs in whatever bootstraps their
application.

`pint.json` still excludes that tree even though git ignores it, because Pint reads the filesystem rather than the
index. It has to: Pint and the build both want to own the formatting of a generated file, so without the exclusion they
rewrite each other. The package emits Pint-canonical output and a test keeps it that way; excluding it is the belt to
that braces, and the same advice the README gives consumers. Note that `exclude` only applies to a default scan:
`pint path/to/tree` still formats it, which is how the test that checks the emitted format keeps working.

Two things about this application that will otherwise surprise you:

- **`base_path()` is the Testbench skeleton under `vendor/`, not `workbench/`.** That is what
  `workbench/config/lara-spec-first.php` corrects, and why the paths in it are absolute. It is the package's published
  config file with three keys edited, loaded the way a real application loads its own `config/` directory, enabled by
  `workbench.discovers.config` in `testbench.yaml`. Edit it as you would in a project: the package merges its own
  defaults beneath whatever it finds there, so you only name what differs.
- **Generated classes live under `Workbench\App\Http\Generated`,** because that is the namespace this package's
  `autoload-dev` maps into `workbench/app/`. Anywhere else and they would not autoload at request time.

### Your code runs on 12 and 13

This package supports both. That applies to `src/`, to `tests/`, and to `workbench/` alike.

**The trap:** a normal `composer install` resolves to the _newest_ supported Laravel. Anything that exists only in 13
will pass on your machine and break for every contributor and user on 12, silently, until CI or a bug report catches it.

It is not hypothetical. Workbench scaffolds its `User` model with the `#[Fillable]` and `#[Hidden]` PHP attributes,
which were introduced in Laravel 13; on Laravel 12 those classes do not exist and the model fatals. It has been
rewritten to the property form, which works on both.

Check the lower bound before opening a pull request:

```bash
just check-lowest
# or
composer check:lowest
```

It installs the Laravel floor `composer.json` declares **exactly** (12.55.0 for the `^12.55` alternative, and 13.0.0 for
`^13.0`) with the Testbench that goes with it, runs the full check suite against them, and restores the newest. It
reports failure if the downgrade or the restore itself fails, and when Composer cannot reach the declared floor and
lands on a newer Laravel: a pass always means the floor was really exercised.

Composer 2.9 and newer refuses, by default, a Laravel with a known security advisory, and the floors have some. So the
script turns Composer's security blocking off for that one install, for the whole dependency graph, and the restore puts
it back on. This is for CI and for this check only: nothing is served from that install, and an application should
upgrade Laravel rather than do the same.

Run it on **PHP 8.3**, the version CI uses, for either floor. On PHP 8.4 and newer, Pest 5 and PHPUnit 13 keep Composer
on a newer Laravel than the floor (13.35 where 12.55 was asked), and the script stops on its comparison: its message
names the PHP version as the likely cause.

A bare `composer check:lowest` goes to the lowest of the whole range, which is Laravel 12. CI runs one leg per Laravel
major, and each leg pins its major first (`composer require --no-update` on `illuminate/routing` and
`illuminate/support`). The Laravel 13 floor is therefore tested in CI only. To reproduce it locally, pin the 13
constraint in `composer.json` and run the script the same way. With PHP 8.3 first on your `PATH` (the path depends on
how you installed it; this one is Homebrew on macOS):

```bash
LSF_LARAVEL_PINNED=1 PATH=/opt/homebrew/opt/php@8.3/bin:$PATH composer check:lowest
```

`LSF_LARAVEL_PINNED=1` tells `SupportFloorTest` that `composer.json` is pinned to one Laravel, as it is in a CI leg.
Without it, that test reads the pin as a range that lost an alternative and fails on a file that is not broken.

The development tooling, Pint, Larastan and Pest, is deliberately left at its current version. Otherwise a minor Pint
release that changes a formatting rule would turn this red while the Laravel lower bound is perfectly healthy, and a
failure here needs to mean one thing only: **the lower bound is broken**.

Two habits that prevent most of these:

- **Never assert on framework defaults.** A test that expected the router to be empty passed on Laravel 13 and failed on
  12, because Testbench registers a different number of its own routes. Assert on what _this package_ does, not on the
  state the framework happens to start in.
- **Check the version a symbol landed in** before using it. Laravel's release notes list what each major added. If a
  feature is 13-only, either use the form that works on both, or guard it.

## The demo

`demo/` holds a small events API built in a fresh Laravel app from an OpenAPI contract, one folder per minor release. It
is the last check before a release, and a way to see the package work end to end.

```bash
just demo 0.2                  # the 0.2 demo, against 0.2.* from Packagist
just demo 0.3 my-branch        # a branch of this checkout, installed as a release would ship
```

Through `just` it runs in the same container as the other recipes, with Hurl included, so it needs only Docker and
`just`. It checks that the package installs, that `spec:build`, `spec:make` and `spec:doctor` run, and that the app
answers its Hurl scenarios. [`demo/README.md`](https://github.com/Gcob/lara-spec-first/blob/main/demo/README.md) says
what each part does and how CI runs it.

## Before you open a pull request

Run the full check suite:

```bash
just check
# or
composer check
```

It covers:

| Check      | Command                 | What it does                                                                                  |
| ---------- | ----------------------- | --------------------------------------------------------------------------------------------- |
| Code style | `composer format:check` | Reports Pint (Laravel preset) issues and docblocks that need reflowing, without writing files |
| Static     | `composer analyse`      | Runs PHPStan via Larastan at level 8                                                          |
| Tests      | `composer test`         | Runs the Pest suite against a Laravel app booted by `testbench`                               |

Use `composer format` to apply the formatting rather than only report on them. It runs Pint, then reflows docblock
prose, which [has its own check](#docblock-width).

**One more check needs Node, so it is not part of `composer check` either:**

```bash
just check-markers
```

It fails on a deferred-work marker that names no card, which [the section above](#deferred-work-leaves-a-marker)
describes. Pass `--online` with a token to also fail on a marker whose card has closed; CI does that for you.

**Markdown has its own commands**, one to format it and one to build the documentation site. Both need Node rather than
PHP, so they run outside the container and are not part of `composer check`. Run them whenever you edit documentation,
and the commands are in [`docs/contributing/documentation.md`](./docs/contributing/documentation.md), under
[formatting](./docs/contributing/documentation.md#formatting) and
[the documentation site](./docs/contributing/documentation.md#the-documentation-site).

### Docblock width

Docblock prose is wrapped at 120 columns, the `max_line_length` of `[*.php]` in `.editorconfig`. Pint has no rule that
rewraps a paragraph, so `scripts/format-docblocks.php` does it, the PHP counterpart of `scripts/format-markdown.sh`:

```bash
composer format                   # Pint, then the docblock formatter
composer format:docblocks:check   # lists the files that would change, writes nothing
composer format:docblocks:report  # lists every cramped tag (see below), never fails
```

It rewraps prose only: paragraphs, list items, and the description of `@param`, `@return`, `@throws`, `@var`,
`@internal`, `@deprecated`, `@since` and `@todo`. A `@param`, `@return`, `@throws` or `@var` that runs long continues
under the start of its description, which is how Pint's `phpdoc_align` hangs it, so Pint leaves the result alone. Code
blocks, tables, `@see` and `@link`, `@template`, `@phpstan-*` and `@psalm-*` lines, backtick spans, type expressions
(never split), URLs and the generated goldens are left as written.

**A cramped tag.** Under Pint's hanging indent, a long type and variable name leave a `@param` description little room.
A `@param`, `@return`, `@throws` or `@var` whose description has fewer than 40 columns left on its first line is
"cramped", and the 40 is `docblock_min_description_width` in `[*.php]` of `.editorconfig`, beside the width.
`format:docblocks:check` prints one `warning: file:line, N columns left (@tag)` line on stderr for each, and a warning
alone never changes its exit code. `composer format:docblocks:report` (or `just docblock-report`) lists them all, the
worst first, with a total and the share of described tags. This is watched, never enforced: if the count grows, the
answer is a decision about the style, not a failing build.

**The reformat is one commit `git blame` skips.** The whole codebase was reflowed once, in a commit with nothing else in
it, and `.git-blame-ignore-revs` lists it. GitHub reads that file on its own; for `git blame` on your clone, run once:

```bash
git config blame.ignoreRevsFile .git-blame-ignore-revs
```

A later commit that only reformats goes in the same file.

### What CI runs on your pull request

`.github/workflows/tests.yml` runs those same three commands on GitHub, across PHP 8.3 / 8.4 / 8.5 x Laravel 12 / 13,
plus a lowest-supported-dependency run, which is the work `composer check:lowest` does locally but with one leg per
Laravel major, each at its floor, and the marker check described [above](#deferred-work-leaves-a-marker), which runs
with `--online` there and so also fails on a marker whose card has closed. Every job reports on its own, so a failure
names the cell it belongs to.

They then feed one `All checks passed` job, which is the job **meant to be marked required** on `main`. Whether it
actually blocks a merge is a repository setting rather than anything the workflow decides: until a maintainer requires
it under Settings > Branches, a red run is a red run and merging is still allowed. Either way the suite runs, and it
carries no `paths` filter, so it reports on every pull request including one that only touches Markdown. A required
check that is filtered out never reports, and a pull request waiting on a check that never reports cannot be merged at
all.

Nothing about it replaces `composer check`. A local run costs seconds; a red matrix costs a round trip.

A few expectations:

- **New behavior needs a test.** Bug fixes should include a test that fails before your change.
- **Match the surrounding code.** Naming, structure, and comment density should be indistinguishable from what is
  already there.
- **Keep pull requests focused.** One concern per PR. Unrelated cleanups, however welcome in principle, make a change
  harder to review and to revert. What makes a card, and a pull request, the right size is in
  [`card-management.md`](./docs/contributing/card-management.md).

### Deferred work leaves a marker

Work you notice and are not going to do gets written down where it will be needed, rather than done or forgotten. **What
decides which side of that line it falls on is in
[`card-management.md`](./docs/contributing/card-management.md#when-it-stops-being-overflow)**, and the default there is
to do it rather than to file it.

- **Leave it at the line where a future reader needs it:** `TODO (#N)` in code, `**Open (#N):**` in a document.
- **The number is a card in this repository**, reachable at `https://github.com/Gcob/lara-spec-first/issues/<n>`, and
  `gh issue view <n>` reads it from a terminal. The project board groups the same cards by phase and by lot.
- **The number is what makes it expire.** A bare `TODO` is refused, and a marker naming a closed card is drift.
  `just check-markers` enforces it, and CI runs the same check with `--online` on every pull request.
- **What this package writes into a consumer's project names their half first**, as `TODO (phase 2, #50)`.
  `config/lara-spec-first.php`, the generated tree and Phase 2's published specification are read by people who have
  never seen the board.
- **Only where the code is where you would need to know.** If reading the card is enough, the marker is noise.
- **It is a pointer to tracked work, not a comment about what the code does.** Review must not remove it as one.
- **A card that settles an open question carries the `decision` label.** `just check-markers --online` reads it, and
  requires every open card carrying it to be named by at least one marker. The label stands in for the board's
  `Decision` field, which CI cannot read: that would need the `project` scope, and `GITHUB_TOKEN` does not carry it.
- **Which means labelling a decision card and writing its marker are one change.** Label a card on its own and every
  open pull request goes red until the marker exists, so a decision cannot be filed ahead of the document section it
  belongs in. That is the rule below read forwards rather than a broken check.
- **A marker and its card die in the same commit.**

## Commits and pull requests

### Branch names

`{type}/{card}/{context}`, the card being its number, written bare.

```
docs/28/point-agents-at-the-board
feature/34/contract-schema
chore/70/deferred-work-marker-check
```

| Type        | For                                                         |
| ----------- | ----------------------------------------------------------- |
| `feature/`  | New functionality                                           |
| `bugfix/`   | A bug fix that is not urgent                                |
| `hotfix/`   | An urgent production fix                                    |
| `release/`  | Preparing a release: QA, version bump                       |
| `chore/`    | Maintenance, dependencies, configuration, no business logic |
| `refactor/` | Refactoring with no change in behavior                      |
| `docs/`     | Documentation only                                          |

- **The context is English, kebab-case, brief.**
- **A `Decision` card branches as `docs/`**, since what it delivers is the document that stops saying `Open`.
- **A lot's lesson branches as `docs/` too, on its lot card's number**, as in `docs/{lot card}/lot-N-lesson`, since a
  [lot card](./docs/contributing/card-management.md#a-lot-has-a-card-of-its-own) is a card like any other.
- **Not the Conventional Commit types:** a `feature/` branch carries `feat:` commits, a `bugfix/` or `hotfix/` branch
  carries `fix:`.

### Commit messages

We use [Conventional Commits](https://www.conventionalcommits.org/) for commit messages:

```
feat: register routes from operationId
fix: resolve $ref in multi-file specs
docs: clarify the mocking fallback
test: cover 3.1 nullable type arrays
chore: bump testbench to 10.x
```

The prefix is not decoration: it drives changelog generation and signals whether a change is a patch, a minor, or a
breaking release.

### The commit message names its card

A `prepare-commit-msg` hook reads the card from the branch name and adds a `Refs: #N` trailer. Opt-in, once per clone,
and the same setting turns on [the pre-commit hook](#formatting-hooks) below:

```bash
git config core.hooksPath .githooks
```

A trailer rather than a prefix, since Conventional Commits owns the start of the subject. `Refs:` rather than `Closes:`,
since closing is the pull request's call. Nothing at all when the branch carries no card.

It is a git hook. Read it before enabling it, as the `justfile` header says of every hook here.

For your pull request:

1. Fork the repo and branch from `main`, named as [above](#branch-names), or from the pull request you are stacking on,
   see step 3.
2. Make your change, with tests. Work that overflows the card is done in the same branch, in its own commit, see
   [`card-management.md`](./docs/contributing/card-management.md#work-that-overflows-a-card-is-done-inside-it).
3. Read the branch's `git log` and decide whether it ships as one pull request or
   [several](./docs/contributing/card-management.md#the-split-is-decided-once-when-the-pull-request-opens). A pull
   request stacked on another one branches from that one rather than from `main`, which is the one exception to the step
   above.
4. Open the PR against `main`, describing **what** changed and **why**. Link the related issue. Where the work diverged
   from the card, say **why the original plan was wrong**; where it did not, write nothing.
5. A maintainer will review. Expect questions. They are about the code, never about you.

### Formatting hooks

Two hooks run the formatters for you. Both only call the commands above, and neither is required: CI is the gate.

**Before a commit.** `.githooks/pre-commit` is enabled by the `core.hooksPath` setting above. It checks the staged PHP
files with `php scripts/format-docblocks.php --check`, and the staged Markdown files with
`scripts/format-markdown.sh --check` when Node is installed. It never rewrites a file. When one is not formatted, the
commit stops, the files are listed, and the command that fixes them is printed:

```bash
composer format      # PHP: Pint, then the docblock formatter
composer format:md   # Markdown
```

Cramped-tag warnings are shown too, and never stop a commit. When `php` is missing or the formatter itself fails, the
hook says the check was skipped and why, and lets the commit through. Stage the result and commit again.
`git commit --no-verify` skips the hook once. It reads the working-tree copy of each staged file, so a file staged only
in part with `git add -p` is checked as a whole.

**After an edit, in Claude Code.** `.claude/settings.json` is committed and holds one thing: a `PostToolUse` hook on
`Edit` and `Write` that runs `scripts/format-edited-file.sh`. It reads the edited path from the hook's input and formats
only that file: Pint then the docblock formatter for PHP, Prettier for Markdown. It never blocks the edit. A formatter
that fails is printed and skipped. `.gitignore` ignores the rest of `.claude/`, so your own `settings.local.json` and
agents stay yours.

CI runs the docblock check as part of `composer format:check`, so a docblock wrapped at the wrong width fails the "Code
style and static analysis" job. A cramped tag only prints its warning there.

## Scope: what belongs in this package

`lara-spec-first` is **Spec-First**: the OpenAPI contract is the source of truth, and PHP follows from it.

Contributions that fit naturally:

- Anything that makes the spec more authoritative over the running application.
- Anything that eases migration for existing Laravel apps adopting the pattern route by route.
- Better OpenAPI coverage (`$ref` resolution, `oneOf`/`anyOf`, 3.1 features).
- Migration tooling that helps a Code-First app become Spec-First. Generating a spec from existing PHP is explicitly
  **in scope**, but as a _one-time on-ramp_ (see [Phase 3](./README.md#phase-3-legacy-bridge-and-ecosystem)), not as an
  ongoing workflow. Tools like `Scramble` already extract specs well; we want to build on them and on making that
  cutover verifiable, not to reimplement them.

Contributions that likely do **not** fit:

- Keeping PHP as the permanent source of truth, meaning anything that regenerates the spec from code on every build, or
  treats the two as needing to stay in sync in both directions. That is Code-First, and it is the problem this package
  exists to solve. The spec leads; the code follows.

## Code of conduct

Be decent to each other. Assume good faith, critique the code and not the person, and remember that most people here are
volunteering their evenings. Behavior that makes others unwelcome is not tolerated, regardless of the technical merit
attached to it.

## License

By contributing, you agree that your contributions will be licensed under the
[MIT License](https://github.com/Gcob/lara-spec-first/blob/main/LICENSE) that covers this project.
