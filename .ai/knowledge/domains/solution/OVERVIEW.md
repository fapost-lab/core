---
id: domain-solution
type: domain
status: active
summary: "Installed Solution packages: manifest discovery and validation, catalog and cache, platform:update, per-tenant activation, the console extension registry and publication of prebuilt console UI"
domains:
  - solution
topics: []
load: domain
paths:
  - "app/Domains/Solution/**"
  - app/Console/Commands/Platform/UpdatePlatformCommand.php
  - app/Console/Commands/Platform/CacheSolutionsCommand.php
  - app/Console/Commands/Platform/ClearSolutionsCacheCommand.php
  - "tests/*/Domains/Solution/**"
  - "tests/Fixtures/Solution/**"
  - tests/Support/FakeVendor.php
  - app/Console/Commands/Platform/ActivateSolutionCommand.php
  - app/Console/Commands/Platform/DeactivateSolutionCommand.php
  - app/Console/Commands/Platform/ListSolutionsCommand.php
  - app/Console/Commands/Platform/SolutionTenantCommand.php
  - database/migrations/tenant/2026_10_14_000001_create_solution_activation_tables.php
  - tests/Feature/Tenancy/PostgresSolutionActivationTest.php
  - tests/Support/InstallsFakeSolutions.php
  - tests/Support/InMemorySolutionActivationStore.php
  - "app/Infrastructure/Solution/**"
  - "tests/Unit/Infrastructure/Solution/**"
  - tests/Architecture/SolutionBoundariesTest.php
  - "tests/Fixtures/Solutions/**"
  - tests/Support/InstallsShowcaseSolution.php
  - app/Http/Controllers/Admin/SolutionController.php
  - app/Http/Shell/SolutionsPresenter.php
  - "resources/js/pages/Console/AdminSolutions/**"
  - tests/Feature/Console/AdminSolutionsConsoleTest.php
  - config/solutions.php
  - tests/Support/FakeSolutionEntitlement.php
  - "tests/Fixtures/Connectors/**"
  - "testing/**"
  - "tests/Feature/Testing/**"
  - tests/Support/FakeSolutionStorefront.php
  - app/Console/Commands/Platform/WatchSolutionsUiCommand.php
  - app/Console/Commands/Platform/PublishSolutionsCommand.php
  - "resources/stubs/solution/**"
  - app/Console/Commands/Platform/MakeSolutionCommand.php
reviewed_at: 2026-11-30
---
# Solution

## Responsibility

Finds the Solution packages installed in this image, checks their manifests and answers which of
them Core may use. A Solution is a Composer package of `type: fapost-solution` whose `composer.json`
carries an `extra.fapost` block (schema 1: `schema`, `id`, `name`, `description`, `provider`,
`actions`, and from Foundation 0.15 the experimental `ui`, the path of its `fapost-ui.json`). The format, its rules and how it evolves are defined once, in Foundation
(`Fapost\Foundation\Solution\Manifest\ManifestSchema` and `ManifestParser`, a pure function over a decoded
`composer.json`); this domain adds only what needs the installation. See
`adr-20261010-solution-manifest-is-data-in-composer-json` for why.

- `InstalledPackagesReader` reads `vendor/composer/installed.json` (both formats) for the type and
  version, and each package's own `composer.json` for the manifest, so a `dev:link`ed checkout shows
  an edit at once.
- `SolutionManifestValidator` applies the Foundation rules, then checks the provider class exists and
  extends `AbstractSolutionServiceProvider`, and that no two packages claim one `id` or one chat command (`extra.fapost.commands`). Fail closed: a
  package with a violation, and both packages of a collision, never reach the catalog.
- `InstalledSolutions` is the read-only catalog (`all`, `find`, `has`) that later work builds on
  (activation storage keyed by `id`, the registrar, the activation screen). `CoreInstalledSolutionCatalog`
  answers Foundation's `InstalledSolutionCatalogInterface` from it for operator packages.
- `SolutionCache` compiles the valid Solutions to `bootstrap/cache/fapost-solutions.php`. It is an
  accelerator only: it records size and mtime of installed.json and of each Solution's composer.json,
  a missing or stale file is ignored and the catalog is built in memory, and a request never writes it.
- `SolutionServiceProvider` boots the provider of every valid Solution itself (owner decision, 2026-10-10)
  and, in an `$app->booting()` callback (after every `register()`, before any `boot()`), hands each provider
  a registrar of its own through `registerExtensionsWith()` (`adr-20261014-solution-actions-registered-per-process`).
  The port is `Contracts/SolutionRegistrarFactoryInterface`; the implementation, `SolutionCoreRegistrar`, is in
  `app/Infrastructure/Solution` because it writes into the Flow registries. It accepts
  `registerActionHandler` for ids in the Solution's `extra.fapost.actions` and `registerNodeHandler` for types in
  `extra.fapost.nodes` (`<id>.<name>`, `category()` a `NodeCategory` value or the Solution id), `registerCommandActionType`
  and `registerCommand` for `extra.fapost.command_types` / `extra.fapost.commands` (`adr-20261127-solution-chat-commands`), and its factory
  adds the Solution's state namespace (its id) to Flow's `StateNamespaceRegistry` when the manifest says
  `state: true` (`adr-20261113-solution-node-types-and-state-namespace`); every other call, an undeclared id or
  type and a duplicate throw at boot (and degrade that Solution, below). Whether an action may run for a tenant is asked per call through the Flow port
  `SolutionAvailabilityInterface` (`solution_inactive`, `solution_degraded`). A `fapost-solution` package may carry no `extra.laravel.providers` entry at all (an empty
  list is fine): the manifest rejects any entry, in any spelling, because package discovery would boot it
  whether or not its manifest holds up.
  It binds each provider's `boot` method to `Providers/SolutionBootGuard`, which opens and closes the console registry for that
  Solution's id around the real `boot()`, and freezes the registry once the application has booted (`solutions.freeze_console_registry`,
  off in `phpunit.xml` only, because tests register fixture Solutions after boot).
- Boot failure isolation (`adr-20261128-solution-boot-failure-isolation`): whatever a Solution's provider throws in
  `register()`, `registerExtensionsWith()` (registrar refusals included) or `boot()` degrades that Solution alone, in that
  process. `Services/DegradedSolutions` (process singleton, first failure per id: `DTO/SolutionBootFailure` with
  `Enums/SolutionBootPhase`) records it; a failure in the extensions or the boot phase (its own `booting()`/`booted()`
  callbacks included, run by `SolutionBootGuard`) withdraws everything the Solution registered (actions, node, trigger and
  command action types, chat commands, its state namespace; `SolutionRegistrarFactoryInterface::withdraw()`) and drops its
  console declarations (`ConsoleExtensionRegistry::discard()`); an unregistered id whose prefix is a degraded Solution's
  still answers `solution_degraded`. `ActiveSolutions` leaves it out for every tenant (`isDegraded()`, `bootFailureOf()`);
  nothing is stored. It is reported (`Exceptions/SolutionBootFailedException`) at most once per Solution and error every
  10 minutes; the screen's card carries `degraded`, `solutions:list` shows `degraded`, `RunsSolutionJob` postpones its jobs
  while it would be active for the tenant (limit 48), and `platform:update` phase 2 refuses it. Connectors are not isolated. Proof: `SolutionRegistrationBootTest`
  (the `broken` fixture, `tests/Fixtures/Solution/BrokenServiceProvider.php`, in each phase) and `SolutionLifecycleTest`.
- Connectors (`adr-20261016-connector-package-type`, experimental): packages of `type: fapost-connector`
  are found by the same `InstalledPackagesReader` scan; `SolutionManifestValidator` skips them silently,
  `ConnectorManifestValidator` applies Foundation's `ConnectorManifestParser`, then checks the provider
  extends `AbstractConnectorServiceProvider` and that no two connectors share an id or a channel type.
  `SolutionDiscoverer::discoverAll()` returns both discoveries (`ExtensionDiscovery`) after removing ids
  claimed by a Solution and a connector at once; `discover()` keeps returning the Solution half.
  `InstalledConnectors` is the catalog; `SolutionCache` keeps it under a `connectors` key of the same file
  (a file without that key is stale for connectors only). `SolutionServiceProvider` registers connector
  providers before the Solution ones, with no activation. In the same `booting()` callback, before the Solutions,
  each connector gets its own registrar through `registerChannelsWith()` (port `Contracts/ConnectorRegistrarFactoryInterface`,
  implementation `App\Infrastructure\Solution\ConnectorChannelRegistrar`). It accepts only types the manifest
  declares, refuses a built-in type (`ChannelTypeEnum`) and a duplicate, checks every class against its Foundation
  interface and each media class's `channelType()`, then adds the channel to `Channels\ConnectorChannels` and tags its
  media classes into Media's registries. `platform:update` refuses a declared type the connector did not register.
- Console UI (`adr-20261014-solution-console-ui`, experimental; rules in `conventions/solution-console-ui.md`):
  - `Console/ConsoleExtensionRegistry` implements Foundation's `ConsoleExtensionsInterface`: a process
    singleton (it depends on the image, never on a tenant) that accepts declarations only inside a Solution
    provider's `boot()`, binds each to that Solution's id, checks names are its own, keys unique per point and
    target, one application per Solution and none for the ids `console`/`admin`; it keeps the `routes()` and
    `assistantRoutes()` closures. Reading it per request (activation, ability, assistant), the routes, the
    shared prop `extensions` and the import map live in `app/Http/Shell` and `app/Http/DataTable`, outside this
    domain, because they need Staff, Assistant and the Gate.
  - `SolutionUiBundleReader` reads `fapost-ui.json` (Foundation's `UiBundleParser`, then the files: each listed
    file exists inside the directory, the directory is not the package root, no file with PHP in its name, no
    link out, only static extensions are published — others are warnings, hidden paths skipped).
  - `SolutionUiPublisher` checks every bundle against the components the registry names (before migrations)
    and copies the allowed files to `public/solutions/<id>/<hash>/` (hash = 12 hex of sha256 of
    `fapost-ui.json`) through a temporary sibling; it keeps the current and the previous build.
  - `PublishedSolutionUi` answers which bundles are published, from `SolutionCache` when fresh, otherwise from the
    files; a changed build is not served before the next `platform:update`, or, on a development machine, before
    `solutions:watch` publishes it.
  - `solutions:watch` (`WatchSolutionsUiCommand`) is the development loop: it polls every Solution's bundle (polling,
    because the author's Node runs on the host and Core in a container), publishes a changed hash through
    `SolutionUiPublisher` and rewrites `SolutionCache`, so a running Core serves the build `vite build --watch` wrote.
    It is the only writer of `public/solutions/` and of the cache besides `platform:update`, `solutions:publish` and
    `solutions:cache`, and
    refuses production; a request still never writes either. It reads the catalog and the PHP declarations once, so
    when `installed.json` or a candidate's `composer.json` changes under it, it forgets the cache rather than
    stamping its old catalog as fresh, and stops. Rejected: publishing from a request (a request would write to the web
    root) and linking `public/solutions/<id>` to `dist/` (it would bypass the publication allow-list).
- Activation per tenant lives in the tenant's schema (`adr-20261014-solution-activation-in-tenant-schema`):
  `solution_activations` (state, one row per Solution) and `solution_activation_events` (append-only
  journal), behind `Contracts/SolutionActivationStoreInterface` and `Infrastructure/EloquentSolutionActivationStore`.
  - `ActiveSolutions` (`isActive`, `ids`, `grantFor`) is the only source of the effective state (raw rows and the journal are read through the store port: `all()`, `events()`). Bound `scoped`, memoised per tenant id,
    one lazy indexed query. Active = installed with a valid manifest AND (granted by the operator OR stored `active` and
    allowed by the operator), so a removed package, a broken manifest or a lost grant or entitlement makes a Solution
    inactive with no write; reading never writes the tenant's state. `isEntitled()`/`entitlement()`/`grantFor()` tell screens and commands why one does or does not run.
  - Entitlement (amendments of the activation ADR, 2026-10-16): Foundation's `SolutionEntitlementInterface` is asked
    only by the `scoped` `Services/SolutionEntitlements` (memo per tenant id, one question per tenant and scope, an
    exception reported once and remembered as unavailable). Default `AllSolutionsEntitled` (`bindIf`): everything allowed, nothing granted.
    A **grant** (Foundation 0.25 `SolutionGrant`, source `plan` or `addon`) runs a Solution with no stored row and cannot be turned off
    by the tenant; so the operator is asked whenever a Solution is installed. Fail open in `ActiveSolutions`: stored-active plus the grants of
    the last successful answer, kept per tenant for `LAST_ANSWER_TTL_SECONDS` (24 h) by `Contracts/SolutionGrantSnapshotStoreInterface`
    (`Infrastructure/CacheSolutionGrantSnapshotStore`, the shared cache store, key `fapost:solution-grants:<tenant id>`; not kept for the default).
    Fail closed in `SolutionActivator::activate` (`SolutionEntitlementUnavailableException`); a Solution not entitled is refused for every actor
    (`SolutionNotEntitledException`); a granted one is `Unchanged` on activate and refused on deactivate (`SolutionGrantedException`), also while the operator cannot answer when it is in the last grants.
  - Storefront: Foundation's experimental `SolutionStorefrontInterface` (default `Services/NoSolutionStorefront`, `bindIf`) lists the operator's
    offers and connects one (trial or request). Asked only by `SolutionsPresenter` and `Admin\SolutionController::connect`, never in a job.
  - Directory link: only in single resolution mode (`TenancyResolutionMode::Single`; never in host mode, i.e. SaaS) and only while the storefront is the default `NoSolutionStorefront` (no operator to sell
    anything), the screen shows a "Find more Solutions" link to `SolutionsPresenter::MARKETPLACE_URL`
    (`https://fapost.in/solutions`, a redirect on the website to the docs page `self-hosting/solutions-directory`). The address is one for every FaPost installation and is deliberately not a setting
    or an env variable (owner decision, 2026-11): one directory for everyone, and the redirect lets it move without a release. An operator's storefront replaces the link, it never sits beside it.
  - `SolutionActivator` (`activate`, `deactivate`) is the only writer, with an `ActivationActor` (`user`,
    `console`, `operator`, `system`). Idempotent; row and journal entry in one transaction under a row
    lock; activating a Solution that is not installed throws `SolutionNotInstalledException` (not entitled:
    `SolutionNotEntitledException`; entitlement unreadable: `SolutionEntitlementUnavailableException`),
    deactivating one is allowed; it then drops its tenant's memo. Default: nothing active.
  - `solutions:activate|deactivate|list` need `--tenant=<slug>` and run inside `runForTenant()`; `list` shows the source
    (`plan`, `addon`, `manual`). The `onActivate`/`onDeactivate` hooks are not called, and a grant has no moment to call them in:
    a Solution must not rely on activation hooks for per-tenant setup. Its tables come from its declared migrations instead (below).
- Tenant migrations of a Solution (`adr-20261116-solution-tenant-migrations`): the manifest's `extra.fapost.migrations` (Foundation 0.38)
  names a directory; `SolutionManifestValidator` checks it lies inside the package and records the newest file
  (`InstalledSolution::$latestMigration`) and the digest of every file name (`$migrationsDigest`); a schema is current when
  `solution_schemas.migrations_digest` equals it. `SolutionSchemas::bringCurrent()` is the only caller of `Contracts/SolutionMigratorInterface`
  (`Infrastructure/DatabaseSolutionMigrator`: every pending file, the journal `solution_migrations` and the footprint `solution_schemas`
  in one transaction on the tenant connection, an advisory lock on PostgreSQL, `up()` only, no connection of its own).
  - Activation migrates before it stores (a granted Solution too); `SolutionMigrationFailedException` refuses it. A Solution
    degraded in the process is not migrated: only the intent is stored, `solutions:migrate` skips it with a line and
    `PrepareSolutionSchemaJob` returns (`adr-20261128-solution-boot-failure-isolation`).
  - `solutions:migrate` (run by `platform:update` through `ArtisanPlatformMigrator`, also after a failed tenant) keeps current only
    `SolutionSchemas::idsToKeepCurrent()` (footprint or stored active), and never asks the operator; with `--tenant` it also
    prepares the tenant's effectively active ones.
  - `ActiveSolutions::isReady()` reads `solution_schemas` once per tenant and scope. An active Solution that is not ready answers
    `solution_not_ready` on steps and calls (`SolutionAvailabilityInterface::isReady()`) and 503 "preparing" in the console;
    `App\Infrastructure\Solution\SolutionPreparation` then queues `App\Jobs\Solution\PrepareSolutionSchemaJob` (unique per tenant
    and Solution, queue `solutions.migrate`, Horizon supervisor `solutions`); the admin screen's `preparing` flag asks it too.
    No DDL runs on a step or a page.
  - `platform:update` refuses a path registered with `loadMigrationsFrom()` inside an installed Solution or connector package.
- Background jobs of a Solution (`adr-20261116-solution-jobs`, Foundation 0.39, experimental): a job extends `SolutionJob` and is
  queued only through `SolutionQueueInterface` (`App\Infrastructure\Solution\CoreSolutionQueue`: tenant stamp, ownership by the
  class file's package, scalar-only properties, timeout ≤ 1500 s, queue `solution-jobs.<id>` on `redis-long`). Every job runs behind
  `RunsSolutionJob` (final `middleware()`): tenant gone → drop, stopped → copy in an hour, inside the tenant: degraded in this
  process but on for the tenant → a copy in a minute (counted), inactive → drop, not
  ready → preparation queued and a copy in a minute (48 such postponements at most; a stopped tenant's are unlimited). Queue
  attributes, a `queue()` method, a `middleware` property and `ShouldBeUnique` are refused at dispatch. `SolutionQueues` fills Horizon's `solution-jobs`
  supervisor from the catalog at boot and removes it when nothing is installed.
  - The activation screen is `admin/solutions` (`Admin\SolutionController`, props from `Http/Shell/SolutionsPresenter`,
    page `Console/AdminSolutions`), behind `manage_settings` like tenant settings and usage. It lists only valid Solutions
    (a failing manifest never reaches the catalog, and `platform:update` refuses it first) plus stored-active rows whose
    package is gone ("no longer installed", which can only be turned off). Activate and deactivate are POSTs through
    `SolutionActivator` with `ActivationActor::user(id, name)`, so the journal names the staff user; deactivation asks for
    confirmation and says the data is kept. A granted Solution shows its source (plan or add-on, with an end) and no Turn off; one
    the operator offers shows Connect (with its price) or Request sent; one with neither says Not connected and "not available for
    your plan"; Turn off of a not-connected but stored-active Solution is in Details. What a Solution "registers" is its manifest actions plus its declarations in
    `ConsoleExtensionRegistry`, shown whether or not it is on. `SolutionsPresenter::isActivatable()` is the one place the
    entitlement step (`solution-entitlement-seam`) will be asked what a tenant may have; the controller checks it again.
  - `SolutionUiCompatibility` follows `adr-20261014-solution-console-ui` (Stability): the `kit` range a bundle declares
    (kept on `SolutionUiBundle`, with `vue` and `inertia`; null in a cache older than that) is checked with `composer/semver`
    (a direct dependency since 2026-10-16, owner-approved by the ADR) against `config/solutions.php: console_runtime`;
    Vue and Inertia are checked by major, i.e. whether the range admits any version of the shipped major. A range the
    library cannot read counts as a mismatch. `ConsoleRuntimeConfigTest` holds the config equal to `package-lock.json`.
    A mismatch makes `SolutionsPresenter::isActivatable()` false: the card shows the reason beside a disabled button, the
    controller refuses a direct POST with a flashed reason, and `platform:update` warns (exit 0). Turning off is always
    allowed. An already-active Solution whose range fails after a Core upgrade keeps its activation, flows and data,
    but `SolutionUi::isServable()` (in `app/Http/Shell`) refuses its bundle, so its UI is not served; `SolutionUi::needsUpdate()`
    is the one rule for "on, but needs an update" that the app switcher, its routes (`EnsureSolutionActive`: 503 page) and
    the card's `ui.needsUpdate` all read. The proof is in `SolutionLifecycleTest`.
- `platform:update` also checks that every action a valid manifest declares is registered in the booted
  `ActionHandlerRegistry` (`<package>: extra.fapost.actions[i]: "<id>" is declared but not registered`, exit 1), and every
  declared node type in `NodeHandlerRegistry` (`extra.fapost.nodes[i]`), every declared command action type and chat command
  (`extra.fapost.command_types[i]`, `extra.fapost.commands[i]`, and a command whose config its own type refuses), after the manifest and console UI checks and before any migration.
  `InstalledSolution` carries `nodes`, `state`, `commandTypes` and `commands`; a compiled cache without them is stale.
- `platform:update` (`app/Console/Commands/Platform`) runs in five phases and reports a failure as `Phase <n> (<name>)`:
  validate (manifests, console UI bundles), boot validation (the registry checks above and the landlord-path refusal),
  then (unless `--validate-only`) migrate platform and migrate Solutions through
  `App\Console\Platform\PlatformMigratorInterface` (`migrateLandlord`, `migrateTenants`, `migrateSolutions` — one
  `solutions:migrate --solution=<id>` pass per Solution that ships migrations, so a failure is known by its Solution, at the cost of one tenant walk per such Solution instead of one in all; a tenant that cannot be read fails every pass, which the phase-4 report says;
  console-level and deliberately outside this domain, which only validates, publishes and caches), then activate
  (publish the bundles, write the cache with them). Rollback per phase means: nothing applied is taken back (migrations
  only go up); a landlord failure stops the update; a failed tenant still lets the Solutions migrate but skips activate;
  a failed Solution is rolled back alone by its per-tenant transaction and activate still runs, with exit 1 — it
  degrades only itself through `solution_not_ready`. Boot validation runs before any migration on purpose: the
  registries are built when the command boots and need no database. Proof on the real migrator:
  `PlatformUpdateSolutionRollbackTest`. Any validation violation exits 1 before the database or the cache is touched. `--validate-only` needs no
  database. `solutions:cache` / `solutions:clear` hang on `optimize` / `optimize:clear`; the container
  entrypoint runs `solutions:cache` with the other caches.
- `solutions:publish` (`PublishSolutionsCommand`) is the image build's half of `platform:update`: it calls
  `platform:update --validate-only`, refuses on any of its failures, then publishes the bundles and writes the cache —
  never the migrator or the unserved-channels finder, so it needs no database. It exists because publication otherwise
  happens only after the migrations, which a `docker build` cannot run. The derived-image recipe
  (docs.fapost.in `self-hosting/docker-compose#adding-solutions-to-the-published-images`) builds two images from one
  Dockerfile and one Core version: `FROM core` (overlay, `composer install --no-dev`, `solutions:publish` as `www-data`,
  so a later `platform:update` can touch and prune the build directories) and `FROM web` with `public/solutions`
  copied in, because nginx serves `/solutions/` from its own image and never sees the app container's `public/`.
  The build needs a GitHub token in `auth.json` (a required build secret): the overlay's partial `composer update` scans
  Core's own GitHub VCS repositories (`fapost/foundation`, `fapost/support`) tag by tag through the API, which one
  anonymous build exhausts (60 requests an hour). The SaaS image is built the same way. Proof: `PublishSolutionsCommandTest`.
- `make:solution {id} {package}` generates a new Solution package from the templates in `resources/stubs/solution`
  (`SolutionScaffolder`, input `SolutionScaffold`), because the spec `first-solution` wants the template to move with Core
  instead of ageing in a separate repository. The templates reproduce Hello World (`fapost-lab/solution-hello-world`) and
  nothing it has not proved; an extension point joins them only once a real Solution proved it. Every template ends in
  `.stub` so Pint, vue-tsc and Vite of Core never read it, and uses `%%token%%` placeholders because `{{ }}` belongs to
  Vue and GitHub Actions. The manifest and `fapost-ui.json` are checked with Foundation's parsers before anything is
  written. The prebuilt page asset is a constant: `Home.vue` carries no id and no `<style>`, so its build is the same
  for every Solution, and the generated package's own CI (`ui` job) rebuilds and diffs it — that is where template drift
  shows. The npm pins (`package.json`, `package-lock.json`) follow what Core ships; when Core's kit, Vue or Inertia moves
  past the ranges in the template's `fapost-ui.json`, `MakeSolutionCommandTest` fails on `SolutionUiCompatibility`, and the
  template is rebuilt (npm in a scratch copy) rather than edited by hand. Core's CI job `solution-generated` generates
  `acme/solution-tickets` at the default path on every run that touches PHP or `resources/`, installs it through the
  overlay and runs what the package's own CI runs (`composer validate`, Pint, PHPUnit, the `dist/` rebuild-and-diff), so a
  Core change that breaks the template fails Core's build, not the next author's package. The generated README takes its
  overlay url and `vendor/` paths from `--path` (`SolutionScaffolder::packagePath()`/`coreFromPackage()`, normalised
  lexically: a path outside Core's root, `..` included, is written absolute and needs `FAPOST_CORE_PATH` for the tests);
  the package's own CI template keeps the fixed `packages/<name>` layout.

## Boundaries

- Depends on Foundation, the framework and `App\Domains\Tenancy\Contracts` (for the current tenant);
  PHPat (`SolutionBoundariesTest`) forbids a dependency on any other `App\Domains` namespace, and
  forbids facades and `Illuminate\Database` outside `Infrastructure` and `Providers`, so discovery
  and the services run without a database.
- Not here yet: registrar methods other than `registerActionHandler`, `registerNodeHandler`, `registerTriggerType`,
  `registerCommandActionType` and `registerCommand` (`registerMigrations` stays refused: migrations are declared in the manifest), chained or batched Solution jobs.
  Plugins (`type: fapost-plugin`) are reserved and not discovered.
- The Foundation constraint is not re-checked in Core: Composer refuses to install a package whose
  `require["fapost/foundation"]` does not fit the locked version, and a package Composer did not
  install is not in installed.json.
- The catalog depends on the image alone, never on a tenant, so `InstalledSolutions` may live for the
  life of a worker; workers restart after an upgrade. Activation is the opposite: it depends on the
  tenant, so `ActiveSolutions` is `scoped` and keyed by tenant id (`conventions/worker-safety.md`), and
  `SolutionActivator`/the store are plain `bind`s with no state.

## Entry points

- `app/Domains/Solution/Providers/SolutionServiceProvider.php`
- `app/Console/Commands/Platform/UpdatePlatformCommand.php`, `PublishSolutionsCommand.php`
- `app/Domains/Solution/Services/ActiveSolutions.php`, `SolutionActivator.php`
- `app/Console/Commands/Platform/ActivateSolutionCommand.php`, `DeactivateSolutionCommand.php`, `ListSolutionsCommand.php`
- `app/Http/Controllers/Admin/SolutionController.php`, `app/Http/Shell/SolutionsPresenter.php`, `resources/js/pages/Console/AdminSolutions/`
- `app/Domains/Solution/Console/ConsoleExtensionRegistry.php`, `Services/SolutionUiPublisher.php`
- Tests: `tests/Unit/Domains/Solution`, `tests/Feature/Domains/Solution`; a throwaway vendor tree is
  built by `tests/Support/FakeVendor.php` from the fixture package in `tests/Fixtures/Solution`. The console
  fixture `showcase` (every point, both route kinds, a committed hand-written `dist/`) is
  `tests/Fixtures/Solutions/Showcase`, installed by `tests/Support/InstallsShowcaseSolution.php`.
- A real Composer-installed Solution lives outside Core: `fapost-lab/solution-hello-world` (id `hello`, one action,
  one console page from a committed `dist/`), installed by the composer overlay and tested inside Core by its own CI on
  Core's main and latest release, and by Core's CI (job `solution` in `.github/workflows/ci.yml`) on every Core
  pull request, at a pinned commit: a change in the Solution's repository never turns a Core PR red, and the pin is
  moved on purpose in a Core PR. It stays beside the generated package (`solution-generated`) because it is code
  Core's templates did not produce. It is the check that the overlay → installed.json → manifest → provider → bundle path
  works for a package Core never names; the fixtures above cannot prove that, because FakeVendor builds the vendor tree.
  Its tests use only Foundation and the Solution testing kit below.
- The same Solution is also installed from the published channels by the `images` job
  (`docker/check-solution-install.sh`): from Packagist at an exact version (an overlay with no `repositories`), on
  images derived from the pull request's own `core` and `web` images by the derived-image recipe, whose Dockerfile the
  script reads from `docs/site/self-hosting/docker-compose.mdx` so the documented recipe is the one tested; `@fapost/ui`
  comes from npm through the image's `npm ci`. No dev links, no `packages/`. A failure there and not in `solution` is a
  difference between the published packages and the local checkouts. The derived build uses the engine's `default`
  builder, because the job's docker-container builder cannot see images loaded with `load: true`. The `solution` job's
  commit pin is the commit of that release, so both jobs test the same code: the two pins move together, on purpose.
- The Solution testing kit is `testing/` (`Fapost\Testing\`, Core's autoload-dev, `@experimental`), documented in
  `docs/site/extending/testing.mdx`. It lives in Core, not Foundation or its own package, because a Solution's tests
  always run inside a Core checkout: the kit is always the version of the Core under test, and a Core change that breaks
  it fails Core's CI in the same pull request (gate of `solution-testing-kit`, 2026-10-16). `Fapost\Testing\Support`
  and `Concerns` are `@internal`. Keep three things honest when changing Solution internals: Core's `FeatureTestCase`
  uses the kit's `PreparesCoreDatabase`, so the database set-up is one; the singletons a new request would not carry
  are listed once, in `SolutionRequestState`, which `InstallsShowcaseSolution` uses too — a new per-request Solution
  singleton goes there; and `tests/Feature/Testing/SolutionTestCaseTest.php` exercises every kit method on the
  showcase fixture (with the `showcase.ping` action). State shared across test classes in one process lives in
  `CoreDatabaseState`, never in a trait's static property: a trait static is copied per using class.
- The lifecycle proof is one suite, `tests/Feature/Domains/Solution/SolutionLifecycleTest.php`: the fixtures `feedback` (actions)
  and `showcase` (console UI) installed together, `platform:update --validate-only` and the full update, activation for
  tenant A, a real flow whose `call` node reaches the action through the FlowEngine, the builder's test call, the
  console pages, tenant B answering `solution_inactive` throughout, deactivation, reactivation and a worker-like
  sequence with `forgetScopedInstances()` between jobs. On PostgreSQL tenant B has a real schema and the Eloquent
  store is used; SQLite has no schemas, so the scenario there uses `InMemorySolutionActivationStore`, and a second
  test drives the same chain through `solutions:activate|deactivate` on the real store. Change the chain (a new
  link, a new refusal) and extend that suite, not only the unit test of the link.
