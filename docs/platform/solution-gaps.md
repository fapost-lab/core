# Solution contract gaps

A record of every contract gap a Solution hit, or a spec named while designing one. It is the input for the
contract additions of the `first-solution` direction (phase 1) and for the extension docs. It describes what was
found, not what to build: closing a gap is its own task. The rule that keeps it current is
`convention-solution-gap-record`.

## What counts

A gap is a missing contract or seam in Core, Foundation, the UI contract or the preset, without which a Solution
cannot be built, installed or run.

Not a gap: a Solution's own tables, pages, roles and permissions; a bug in Core (for example `platform:install`
on a clean database); a GitHub token in a build recipe; `docker compose pull` (F8).

## Adding and updating entries

The task that hits a gap appends an entry in the same change. Take the next free id; never renumber or reuse an
id. When a gap closes, update its status in place, in the change that closes it.

Each entry has: **Needed** (the missing contract), **Where hit**, **Workaround**, **Core files consulted** (only
files the source names; otherwise "not recorded"), **Status**.

**Where hit** is one of:

- `named in spec <id> (design)`: named while designing, not yet met by a build;
- `hit by task <id>`: met during that task's work.

**Status** is one of:

- `open`, with `fix in flight: <task>` when the fix is not on main yet;
- `closed — Foundation <v>`;
- `closed — @fapost/ui / @fapost/vite-plugin-solution <v>`;
- `closed — Core #<PR>`, for installation seams that have no Foundation contract;
- `won't fix — <reason>`.

## Summary

| Id | Gap | Status |
|---|---|---|
| G1 | Solution tables in the tenant schema | closed — Foundation 0.38 |
| G2 | Background jobs on a Solution queue | closed — Foundation 0.39 |
| G3 | Own node types and state namespace | closed — Foundation 0.36 |
| G4 | Schedule | open |
| G5 | Console pages and routes | closed — Foundation 0.15 (console part) |
| G6 | Public unauthenticated or cross-origin routes | won't fix |
| G7 | Publishing a static asset at a stable installation address | open |
| G8 | Storing a file in the tenant's media | open |
| G9 | Reading the tenant's channels and their public links | open |
| G10 | Channel-type requirements in the manifest | open |
| G11 | Pausing and resuming a Solution's channels | open |
| G12 | Onboarding wizard steps from a package | open |
| G13 | Tenant content languages for a Solution | open |
| G14 | An action knows its contact and returns reply data | open |
| G15 | Sending a message to a contact from a Solution | open |
| G16 | `call@2` with action schemas | open |
| G17 | Solution quota keys | open |
| G18 | Data accessors | open |
| G19 | A shared AI contract for other Solutions' screens | open |
| G20 | Preprocessing inbound messages before a flow | open |
| G21 | Solution roles and permissions, name collisions | open |
| G22 | Flow templates from a Solution | open |
| G23 | Publishing console UI when the image is built without a database | closed — Core #570 |
| G24 | nginx serves `/solutions/` from its own `web` image | closed — Core #570 |
| G25 | A rebuilt bundle is not served until `platform:update` | closed — Core #566 |
| G26 | The preset writes `fapost-ui.json` before the modules | closed — `@fapost/vite-plugin-solution` 0.1.2 |
| G27 | A private Solution package in the SaaS image | open |

## Entries

### G1 — Solution tables in the tenant schema

- **Needed:** a Solution's own tables in each tenant schema.
- **Where hit:** named in spec `dacha-cooperative` (phase 0) and spec `ai-solution` (phase 0) (design).
- **Workaround:** none recorded. `SolutionCoreRegistrar::registerMigrations` answers unsupported.
- **Core files consulted:** `SolutionCoreRegistrar::registerMigrations`.
- **Status:** closed — Foundation 0.38 (manifest `extra.fapost.migrations`, #369). The registrar method stays unsupported.

### G2 — Background jobs on a Solution queue

- **Needed:** jobs on a queue of the Solution's own.
- **Where hit:** named in spec `ai-solution` (phase 0) (design).
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** closed — Foundation 0.39 (`SolutionQueueInterface`).

### G3 — Own node types and state namespace

- **Needed:** a Solution's own flow node types and a namespace for its flow state.
- **Where hit:** named in spec `ai-solution` (design). `registerNodeHandler` refused.
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** closed — Foundation 0.36 (`solution-node-types`).

### G4 — Schedule

- **Needed:** a schedule for a Solution (monthly reminders).
- **Where hit:** named in spec `dacha-cooperative` (phase 0) (design). `registerSchedule` answers unsupported.
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** open.

### G5 — Console pages and routes

- **Needed:** console pages and routes for a Solution.
- **Where hit:** named in spec `dacha-cooperative` ("Solution routes") (design).
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** closed — Foundation 0.15 for the console part (`ConsoleExtensionsInterface::routes()` and `assistantRoutes()`). `registerRoutes` stays unsupported.

### G6 — Public unauthenticated or cross-origin routes

- **Needed:** public routes without authentication, or cross-origin (Core has no CORS).
- **Where hit:** named in spec `web-widget` (design).
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** won't fix — web-widget decided its launcher needs no public PHP route (a static asset instead, see G7), and the public chat endpoint belongs to the `web` connector.

### G7 — Publishing a static asset at a stable installation address

- **Needed:** a way for a Solution to publish a static asset at a stable address of the installation.
- **Where hit:** named in spec `web-widget` ("Launcher on a site") (design).
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** open (Foundation and Core).

### G8 — Storing a file in the tenant's media

- **Needed:** storing a file (a logo, with quota) in the tenant's media.
- **Where hit:** named in spec `web-widget` ("Logo") (design).
- **Workaround:** none recorded. Core's upload UI is unreachable from a bundle, and Foundation `Media/` holds only channel contracts.
- **Core files consulted:** not recorded.
- **Status:** open.

### G9 — Reading the tenant's channels and their public links

- **Needed:** reading the tenant's channels and their public links.
- **Where hit:** named in spec `web-widget` (design).
- **Workaround:** none recorded.
- **Core files consulted:** `ChannelProfileInterface::publicLink()`, `ChannelPublicLinks`.
- **Status:** open.

### G10 — Channel-type requirements in the manifest

- **Needed:** a Solution declares in its manifest which channel types it requires.
- **Where hit:** named in spec `web-widget` (phase 2) (design). The early `requires_capabilities` sketch in `solution-activation-lifecycle` is the same class.
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** open (Foundation and Core).

### G11 — Pausing and resuming a Solution's channels

- **Needed:** pausing and resuming a Solution's channels (a Core seam).
- **Where hit:** named in spec `web-widget` ("Switching off") (design).
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** open.

### G12 — Onboarding wizard steps from a package

- **Needed:** onboarding wizard steps contributed by a package.
- **Where hit:** named in spec `web-widget` ("Setup wizard") (design).
- **Workaround:** none recorded. The contract is designed in `onboarding-extension-steps` and waits for its first consumer.
- **Core files consulted:** not recorded.
- **Status:** open.

### G13 — Tenant content languages for a Solution

- **Needed:** the tenant's content languages available to a Solution. Open question: a contract over `LanguageResolverInterface`, or everything in the script.
- **Where hit:** named in spec `web-widget` (open question) (design).
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** open.

### G14 — An action knows its contact and returns reply data

- **Needed:** an action learns its contact and returns data for the reply.
- **Where hit:** named in spec `dacha-cooperative` (phase 0) (design).
- **Workaround:** none recorded. `CallContext` carries `contactId`; no contact-reading contract is visible (`Flow/Contracts` has `ContactWriterInterface`). Whether that suffices is for the dacha task to decide.
- **Core files consulted:** not recorded.
- **Status:** open.

### G15 — Sending a message to a contact from a Solution

- **Needed:** sending a message to a contact from a Solution (reminders). Open question: `MessageSenderInterface`, a flow run, or a broadcast.
- **Where hit:** named in spec `dacha-cooperative` (open question) (design).
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** open.

### G16 — `call@2` with action schemas

- **Needed:** `call@2` with action schemas: a palette entry, a form, outcomes, waiting for a job.
- **Where hit:** named in spec `ai-solution` (phase 0) (design).
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** open.

### G17 — Solution quota keys

- **Needed:** quota keys owned by a Solution.
- **Where hit:** named in spec `ai-solution` (phase 0) (design).
- **Workaround:** none recorded. The docblock of `LimitRegistryInterface` names Solutions as future registrars; ownership and metering are undecided.
- **Core files consulted:** not recorded.
- **Status:** open.

### G18 — Data accessors

- **Needed:** data accessors for a Solution.
- **Where hit:** named in spec `ai-solution` (phase 0) (design). `registerDataAccessor` answers unsupported.
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** open.

### G19 — A shared AI contract for other Solutions' screens

- **Needed:** a common AI contract that other Solutions' screens can use.
- **Where hit:** named in spec `ai-solution` (phase 3) (design).
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** open.

### G20 — Preprocessing inbound messages before a flow

- **Needed:** preprocessing of inbound messages before a flow (voice-to-text). Needed only if voice-to-text is not an action.
- **Where hit:** named in spec `ai-solution` (open question) (design).
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** open.

### G21 — Solution roles and permissions, name collisions

- **Needed:** roles and permissions of a Solution, and a rule for name collisions.
- **Where hit:** named in spec `solution-activation-lifecycle` (early design and an open question) (design).
- **Workaround:** a Solution's own route policies are already the norm (`convention-solution-console-ui`).
- **Core files consulted:** not recorded.
- **Status:** open.

### G22 — Flow templates from a Solution

- **Needed:** flow templates shipped by a Solution.
- **Where hit:** named in spec `solution-activation-lifecycle` (early design) (design).
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** open.

### G23 — Publishing console UI when the image is built without a database

- **Needed:** publishing a Solution's console UI when the image is built with no database.
- **Where hit:** hit by task `solution-derived-image`.
- **Workaround:** none recorded.
- **Core files consulted:** `platform:update` phase 5, `PublishedSolutionUi`, `SolutionUiPublisher`.
- **Status:** closed — Core #570 (`solutions:publish`: the `platform:update --validate-only` checks, then the console UI published and the catalog cached, with no database).

### G24 — nginx serves `/solutions/` from its own `web` image

- **Needed:** the `web` image, which nginx serves `/solutions/` from, must carry the published Solution UI.
- **Where hit:** hit by task `solution-derived-image`.
- **Workaround:** a two-stage Dockerfile with `COPY --from=core public/solutions`.
- **Core files consulted:** not recorded.
- **Status:** closed — Core #570 (the documented recipe in docs.fapost.in `self-hosting/docker-compose`: one Dockerfile, targets `core` and `web`, the `web` target copies `public/solutions` from `core`).

### G25 — A rebuilt bundle is not served until `platform:update`

- **Needed:** a rebuilt bundle served without running `platform:update`.
- **Where hit:** hit by task `solution-dev-loop`.
- **Workaround:** none recorded.
- **Core files consulted:** `PublishedSolutionUi`, `SolutionUiPublisher`.
- **Status:** closed — Core #566 (`solutions:watch`).

### G26 — The preset writes `fapost-ui.json` before the modules

- **Needed:** the preset writes `fapost-ui.json` after the modules it describes.
- **Where hit:** hit by task `solution-dev-loop`.
- **Workaround:** none recorded.
- **Core files consulted:** not recorded.
- **Status:** closed — `@fapost/vite-plugin-solution` 0.1.2.

### G27 — A private Solution package in the SaaS image

- **Needed:** a private Solution package installed in the SaaS image (a token at build time).
- **Where hit:** named in spec `dacha-cooperative` (phase 0) (design).
- **Workaround:** the `auth.json` build secret of the derived-image recipe (G23, G24) may cover it; not verified on a private package.
- **Core files consulted:** not recorded.
- **Status:** open.
