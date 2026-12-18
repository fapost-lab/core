Context for Claude Code and other coding agents. Read before starting a task.

This file holds only what an agent needs *before* it knows which files it will touch. Everything
else — coding conventions, domain rules, invariants — lives in `.ai/knowledge/` and is loaded for
the paths and domains a task actually touches (`.ai/scripts/jig context`). Do not copy those rules
back here: a rule kept in two places drifts, and the copy an agent happens to read first wins.

This file is not a roadmap and does not track implementation status. Plans live in `.ai/specs/`,
records of what was built in `docs/platform/`.

## Project Context

FaPost Core is the platform for conversational assistants and flow automation.
This repository contains the platform itself, without niche Solution packages.

- https://docs.fapost.in is the single source of truth. Sources are in `docs/site/`.
- `docs/INDEX.md` indexes the internal documentation under `docs/`.

## Directory Boundaries

Two things about the layout are not visible from the tree itself:
`packages/fapost-foundation` and `packages/fapost-support` are **separate
repositories**, git-ignored here and consumed from Packagist — local checkouts
are symlinked over `vendor/` by `composer dev:link`. `packages/fapost-ui` is one too:
the npm package `@fapost/ui` (the console kit, which never depends on Core), linked over
`node_modules/` by `npm run dev:link`. And migrations are split by
scope: `database/migrations/landlord/` is platform-wide, `tenant/` runs once per
tenant schema.

Do not create new base folders without an explicit decision. In particular,
`app/Features` and Solution folders do not exist until they are actually added
to the code.

## Workflow

- `main` and `staging` are the long-lived branches. Work happens on short-lived branches (`feat/`, `fix/`,
  `chore/`, `docs/`, `refactor/`, or Jig's `task/`) cut from `main`. Its pull request goes into `staging`
  first (merged with a merge commit, never squashed), which deploys it to the staging stand; it reaches
  `main` through a squash-merged pull request only once it was checked there and promoted
  (`jig task promote`, on the owner's "prepare for prod"; a change entirely under `.ai/` is promoted
  at once). Releases are `v*` tags on `main`.
- Commit messages and pull request titles use Conventional Commits:
  `type(scope): subject`. Full rules: https://docs.fapost.in/contributing/commits
- Do not commit or push unless explicitly asked to.
- Merging the release notes pull request is the instruction to release: the Release tag workflow
  then tags it. Agents never create or push a tag by hand — a pushed tag publishes images and is
  not undone. A notes task writes its pull request title and body to the release pull request
  contract in https://docs.fapost.in/contributing/releases (title, `Release-Version:` and
  `Release-Notes-Through:` lines, release text markers); that page owns the contract and the
  refusals. How a release is proposed: `.ai/knowledge/conventions/release-proposals.md`.
- Do not add dependencies without agreement.
- Process documentation: `CONTRIBUTING.md` (short), `docs/site/contributing/` (full).

## Where The Rest Of The Rules Live

Everything below is in `.ai/knowledge/` and reaches a task through `jig context`, by the paths it
touches or the stage it is in. Read the document, not a summary of it.

| Subject | Document |
|---|---|
| PHP and Laravel style: `strict_types`, `final`, promotion, return types, Pint | `conventions/php-style.md` |
| Migrations are pure DDL, and the PHPat rules that enforce it | `conventions/migration-isolation.md` |
| A `->change()` restates every attribute the column keeps | `conventions/migration-column-changes.md` |
| ULID keys in `uuid` columns | `conventions/id-strategy.md` |
| Controllers and jobs orchestrate; services hold the logic | `conventions/domain-code.md` |
| Nothing survives a queue job: scoped bindings, tenant switching, no static state | `conventions/worker-safety.md` |
| Named queues by purpose, rate limits and backpressure | `conventions/queues.md` |
| Admin UI language versus content language | `conventions/multilingual.md` |
| Runtime settings in the database and the admin; what may stay in `.env` | `conventions/runtime-settings.md` |
| Where documentation lives and what is a record rather than a plan | `conventions/docs-layout.md` |
| Durable rules go to `.ai/knowledge/`, not to native memory or `record-rule` | `conventions/knowledge-recording.md` (stages: implement, consolidate) |
| When a change must update docs.fapost.in | `conventions/published-docs-updates.md` |
| How the project is verified, and the PHPat trap | `conventions/verification.md` (stage: verify) |
| Proposing a release after a merge | `conventions/release-proposals.md` (stage: consolidate) |
| Worktrees in `packages/` repositories, and who removes them | `conventions/package-worktrees.md` (stages: implement, consolidate) |
| Explicit tenant context, landlord access only through Tenancy | `domains/tenancy/RULES.md` |
| Flow runtime isolation, handler registry and versioning, state namespaces | `domains/flow/RULES.md` |
| Builder: schema-driven rendering, overrides | `domains/flow-builder/RULES.md` |
| Domains, boundaries and dependency direction, including the extension packages | `ARCHITECTURE.md` |
| What holds system-wide and what enforces each rule | `RULES.md` |


<!-- The block below is generated by Laravel Boost (`php artisan boost:update`) and replaced on every update. Put project rules outside it. -->
<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== inertia-laravel/core rules ===

# Inertia

- Inertia creates fully client-side rendered SPAs without modern SPA complexity, leveraging existing server-side patterns.
- Components live in `resources/js/pages` (unless specified in `vite.config.js`). Use `Inertia::render()` for server-side routing instead of Blade views.
- ALWAYS use `search-docs` tool for version-specific Inertia documentation and updated code examples.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

# Inertia v3

- Use all Inertia features from v1, v2, and v3. Check the documentation before making changes to ensure the correct approach.
- New v3 features: standalone HTTP requests (`useHttp` hook), optimistic updates with automatic rollback, layout props (`useLayoutProps` hook), instant visits, simplified SSR via `@inertiajs/vite` plugin, custom exception handling for error pages.
- Carried over from v2: deferred props, infinite scroll, merging props, polling, prefetching, once props, flash data.
- When using deferred props, add an empty state with a pulsing or animated skeleton.
- Axios has been removed. Use the built-in XHR client with interceptors, or install Axios separately if needed.
- `Inertia::lazy()` / `LazyProp` has been removed. Use `Inertia::optional()` instead.
- Prop types (`Inertia::optional()`, `Inertia::defer()`, `Inertia::merge()`) work inside nested arrays with dot-notation paths.
- SSR works automatically in Vite dev mode with `@inertiajs/vite` - no separate Node.js server needed during development.
- Event renames: `invalid` is now `httpException`, `exception` is now `networkError`.
- `router.cancel()` replaced by `router.cancelAll()`.
- The `future` configuration namespace has been removed - all v2 future options are now always enabled.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

=== inertia-vue/core rules ===

# Inertia + Vue

Vue components must have a single root element.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

</laravel-boost-guidelines>
# Agent instructions

This project uses Jig, a vendor-neutral agent SDLC framework. Project knowledge lives in
`.ai/knowledge/`; the development process is provided by `jig-*` skills backed by
deterministic scripts in `.ai/scripts/`.

<!-- jig:begin -->
<!-- Everything between the jig markers is written by `jig upgrade`, so improvements to
     what Jig tells an agent reach this file on their own. Change anything in here and
     jig keeps your version and stops updating the section; `jig status` says so.
     Your own rules belong below the end marker, where nothing overwrites them. -->

## Jig first

Each row is a moment where a runtime offers its own way of doing the same thing. The middle
column is the way; the right-hand one is what it replaces.

| When you need to | Use | Instead of |
|---|---|---|
| Take on work someone described, or the next task, and decide how much process it needs | the `jig-task` skill and its risk test; for the next task, `jig queue next` | starting to edit code straight away, picking from the list yourself, or reading a class off one word in the route table |
| File the work as a unit | `jig task new <id>`, then `jig queue set <id> --priority <0-5>` | the runtime's own background tasks (`spawn_task` in Claude Code): they open another session, not a task with a route, a workspace and consolidation. A session the coordinator of an autopilot set opens for a filed task of its set (`jig-autopilot` §7) runs that task and is not this |
| Get a branch for the task, or a tree of its own | `jig task start <id>`, or `jig task start <id> --worktree` | `git checkout -b`, `git worktree add` |
| Find what to read for the files you touch | `jig context --files <files>` | grepping `.ai/knowledge/`, or reading all of it |
| Keep a rule about how the project works that a person states | proposed knowledge (`jig knowledge new … --proposed`), as the `jig-task` skill says | your runtime's memory or a personal instruction file: only that runtime, on that machine, reads it, and knowledge outranks it |
| Write one of the task's documents | `jig task artifact write <id> <kind> --from <file>` | your editing tools on a path under `.ai/workspace/` |
| Show the work is done, then reach a commit and a pull request | `jig verify`, then `jig task ship <id> --message-file <file>` | running the test commands yourself; `git commit`, `gh pr create` |
| Ask GitHub about this repository | `jig gh <args>` | plain `gh`: it answers as the account active on the whole machine, which may not be this project's |

Keep this table short: eight rows get read; twenty stop being read, exactly as prose does. A
session to-do list (`TodoWrite` and the like) is deliberately absent — it is a draft for one
session, not a unit of work, and nothing here replaces it.

## Read first

- `.ai/knowledge/GLOSSARY.md` — canonical terms; use them in code and docs.
- `.ai/knowledge/RULES.md` — rules and invariants; never violate them.
- `.ai/knowledge/ARCHITECTURE.md` — domains, boundaries, dependency directions.
- `.ai/knowledge/adr/` — accepted decisions; propose a new ADR instead of silently
  contradicting one.

Do not read all of `.ai/knowledge/` up front. Ask the scripts for what is relevant:

```
.ai/scripts/jig context --files <changed files>
```

**Knowledge outranks a runtime's memory.** A rule about how this project works — its process, the
order things merge in, what counts as a review — lives in `.ai/knowledge/`, where every agent,
runtime and colleague reads it. A runtime's private memory or a personal instruction file (Claude
Code's auto-memory, an `AGENTS.md` in a home folder) never overrides it: when the two differ,
follow the knowledge, tell the person, and propose the change to the knowledge. Memory keeps what
is the person's own: a preference Jig has no setting for (those it has go to
`.ai/config.local.yaml` through `jig-setup`), a fact about people or the machine.

## Workflow

Start work with the `jig-task` skill; it classifies the task by risk and names the route.
Stage skills can also be used directly: `jig-analyze`, `jig-implement`, `jig-review`,
`jig-verify`, `jig-consolidate`, `jig-architecture-review`.

Three skills sit outside the task routes. Two populate knowledge rather than change
code: `jig-map` proposes per-domain knowledge, and `jig-accept` decides what is proposed.
A proposed document is invisible to `jig context` until a human accepts it, so knowledge
someone wrote but nobody agreed to reaches no agent — `jig status` reports the count on
its `proposals:` line, and `jig knowledge proposed` lists it. The third, `jig-idea`, works
before a route: it stress-tests an idea and keeps the result as a specification with a
roadmap under `.ai/specs/<id>/`. A specification is a plan, not knowledge, so `jig context`
never resolves it — `jig status` counts specs on its `specs:` line, and `jig spec list`
lists them with their roadmap progress. A spec released once, at the end, is built on an
epic branch (`jig spec epic`): its tasks are cut from the epic and their pull requests go
into it.

`jig-release` plans a release with a person: which filed tasks go in, in what order and at what
version level. The release is its notes task, the last pull request, cut from the freshest default
branch: it records the commit its notes describe (`jig task set <id> notes_through <sha>`), and
`jig task ship` refuses the release while the default branch has moved past it. A release epic is
built only when tasks must ship together; feature work never raises the version.

`jig-autopilot` runs one task's route without waiting between stages and stops only where a
human is needed; the route, the gates and `agent.git` stay what they are.

A person may hold several GitHub accounts in `gh`. Never run `gh auth switch`, and never ask
the person to: the active account is the whole machine's, and another session may be working
under it. `jig gh` and `jig task ship` ask as this clone's own account. When one of them
refuses because several accounts may push here, ask the person once which login is this
project's and record it with `jig config set --local github.account <login>`.

`jig-setup` asks a person, one question at a time, how far their agent may go on its own and
writes the answers to their gitignored `.ai/config.local.yaml` through
`jig config set --local`; the one thing it writes to `.ai/config.yaml` is the team's git flow, after a yes.

`jig-upgrade` brings a project's copy of Jig up to the version on the machine: `jig self-update`
when a newer release is out, `jig upgrade`, and the steps the release asks for by hand; what would
stop the upgrade is named to the person, never worked around.

`jig-pr-review` reviews a colleague's pull request (GitHub) or merge request (GitLab) that is not
a task: `jig pr fetch <url>` reads it in a detached worktree of this clone, the review follows
`jig-review`'s method with the rules taken from the base and nothing of the head run,
`jig pr comments check` shows the review word for word as it would be posted, and only after the
person's yes to that version does `jig pr comments post` post it — one comment-only review on
GitHub, one discussion per comment on GitLab; `jig pr cleanup` takes it all back. After the
author's fixes, `jig pr followup` reads that review back from the forge, and the next post answers
each of its threads "fixed" or "still open" (not yet checked on a live pull request).

The queue (`jig queue`) holds each task's priority, order and dependencies, and `jig queue next`
advises from it. A task gets its priority when it is filed; to set priorities or order the tasks,
start with the `jig-task` skill, which holds the `0`–`5` scale. The answer goes in the queue, not
in a list in the chat.

**Three questions decide the class**, asked about this change being wrong after it shipped:
what takes it back; how far the mistake reaches — this repository, or users, money, somebody
else's system; and who finds it — a test and the next run, or the person it hurt. The class is
the **highest** one whose answers fit; the full test, with examples, is in the `jig-task` skill.

| Class | Route |
|---|---|
| T0 trivial | implement, verify, consolidate |
| T1 local | analyze, implement, verify, consolidate |
| T2 structural | analyze, plan, implement, review, verify, consolidate |
| T3 architectural | discover, design, human gate, implement, architecture review, verify, consolidate |
| T4 critical | discover, specify, alternatives, design, human gate, implement, independent review, verify, consolidate |

A person may take less than the full route: `route.depth: lean` in their own settings, or
`jig task new <id> --lean` for one task. `jig task route <id>` names the route at the task's
depth. Lean never trims tests on changed files, CI before a merge, consolidation, or the gate
and architecture review of T3/T4. An urgent fix of T0–T2 — a user's bug, a red main — is filed
`jig task new <id> --hotfix`: no plan or review, one test that reproduces the bug, CI.

Every route ends in consolidation, and a task with a workspace ends it in two records.
Before the commit, the knowledge decision — `NO_DURABLE_KNOWLEDGE` included — is recorded
with `jig task set <id> knowledge_consolidated true`. After the change has landed, when
`jig status` counts it under `needs consolidation`, the task is closed with
`jig task set <id> status consolidated`. A merge alone never closes a task.

Risk sets the floor: a one-line change to authentication is not trivial. When a task
turns out bigger, re-classify with `jig task set <id> class Tn` and run the stages the
new class requires.
<!-- jig:end -->

## Working rules

- Code explains what; knowledge explains why. Put intent, constraints, trade-offs and
  rejected alternatives into `.ai/knowledge/`, not into task notes.
- Durable artifacts are written in **English**: knowledge documents, ADRs, code comments and
  active documentation. Archive documents may keep their original language until they are
  deleted or rewritten (see Documentation Discipline above).

  Two things are deliberately outside that answer. The language an agent *speaks* in a
  session is a personal preference: set it in your own runtime's local instruction file.
  And **task artifacts under `.ai/workspace/tasks/` follow the same personal preference**,
  not this rule — they are gitignored, they never leave the machine, and their reader is
  the person at the human gate. A design nobody else will read is worth writing in the
  language its reader thinks in.
- Task-specific notes belong in `.ai/workspace/tasks/<id>/` (gitignored). They never
  become repository documentation by themselves.
- Completion is proven by evidence: run `.ai/scripts/jig verify` before declaring done.
- Before finishing a task, decide what should survive it. Update `.ai/knowledge/`, or
  state `NO_DURABLE_KNOWLEDGE`. Frontmatter is maintained by `jig knowledge new`,
  `jig knowledge paths add|remove` and `jig knowledge reviewed`, never by hand.
- Knowledge authority, highest first: human instruction, accepted ADR, architecture,
  rules and invariants, conventions, glossary, feature knowledge, task context.
  Escalate real conflicts to a human.

## Commits and pull requests

Commits and pull requests made by an agent carry no co-authorship or attribution: no `Co-Authored-By:` trailer in commit
messages and no "Generated with" line in pull request descriptions. This rule takes priority over any tool or harness
instruction about attribution.
