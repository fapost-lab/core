# Rules and Invariants

Normative requirements for this project. Rules say how work must be done; invariants say
what must always hold. Both are enforced in review and verification. Area-specific rules
live in `domains/<domain>/RULES.md`; this file holds only what binds the whole system.

Each entry names its source and what enforces it. "Review only" means nothing fails
automatically when it is broken. The full wording of a constraint lives in the convention or
domain rules named as its source; this file is the index of what holds and how it is checked.

## Invariants

- **Runtime code runs inside an explicit tenant context.** Code that needs a tenant fails fast
  when none is set; there is no fallback to a default tenant and no branching on the deployment
  shape (single- or multi-tenant). Source: `domains/tenancy/RULES.md`, `ARCHITECTURE.md` § System-wide constraints. Enforced:
  `TenantContext::get()` throws when unresolved (`domains/tenancy/RULES.md`); the rest is review only.
- **No job- or tenant-scoped state survives a queue job.** Horizon workers run many jobs per
  process. A singleton must not hold the request, the config repository, the tenant context,
  the current assistant, or anything that transitively holds them; mutable job state lives in
  `scoped` bindings; tenants are switched through `TenantSwitcher::runForTenant()`, restored in
  `finally`; nothing writes static properties between jobs. Source: `conventions/worker-safety.md`, ADR-01 (`docs/platform/architecture/adr/01-octane-ingress-only.md` — cancelled for
  Octane, its worker-safety constraints still stand), ADR-0001.
  Enforced: for the Flow runtime by `tests/Architecture/FlowRuntimeIsolationTest.php` and
  `NodeHandlerScopedDependenciesTest`; elsewhere review only.
- **Migrations are pure DDL.** A migration does not depend on application code, runtime state,
  tenant context, module activation, or another module's tables. Source: `conventions/migration-isolation.md`. Enforced: `tests/Architecture/MigrationTest.php` forbids dependencies on
  `App\Domains` and `App\Services`; helpers such as `config()`, `env()` and `app()` are review only.
- **Tenant-schema models use ULID primary keys in `uuid` columns** through `HasUlidPrimaryKey`,
  with no database default. Source: ADR-03 (`docs/platform/architecture/adr/03-id-strategy-ulid.md`). One named
  exception to "through the trait": a `flow_triggers` key is minted by the builder in the same ULID form, because it is
  the trigger's id in the flow definition before its row exists (`adr-20261119-flow-triggers-in-definition-live-on-publish`).
  Enforced: `tests/Architecture/IdStrategyTest.php` (models in `App\Domains\*\Models` and Eloquent models in `App\Domains\*\Infrastructure`, with named
  exceptions such as the composite-key `FlowCallgraphEdge`).
- **A tenant's effective Solution activation is answered only by `ActiveSolutions`.** It is bound `scoped`,
  memoised per tenant id, and answers installed with a valid manifest AND (granted by the operator OR stored-active and
  allowed) AND not degraded in this process; no other code decides "is it on" from `solution_activations` or keeps activation in a singleton, a static or a
  cross-process cache. Degraded (the Solution's provider threw while the process booted) is a fact of the process, not of a
  tenant: it lives in the process singleton `DegradedSolutions`, written (and reported) only by `SolutionServiceProvider` and
  `SolutionBootGuard` while booting; everything else reads it through `ActiveSolutions` (`adr-20261128-solution-boot-failure-isolation`). The one cross-process copy is the operator's last grants per tenant (`SolutionEntitlements`, 24 h, key
  by tenant id), a cache of the operator's answer read only while the operator cannot answer.
  Raw rows and the journal are read only through `SolutionActivationStoreInterface` (`all()`, `events()`, used by
  `solutions:list` and later screens), and only `SolutionActivator` writes them. Source: `adr-20261014-solution-activation-in-tenant-schema`,
  `conventions/worker-safety.md`. Enforced: `SolutionBoundariesTest` (the domain touches the database only in
  `Infrastructure`); the rest is covered by `ActiveSolutionsTest` and `PostgresSolutionActivationTest`, otherwise review only.
- **Extension packages never depend on Core.** `fapost/foundation` requires no FaPost package,
  `fapost/support` requires only `fapost/foundation`, and neither imports `App\…`. Source: `ARCHITECTURE.md` § Boundaries and dependency direction, ADR-05. Enforced: the packages are separate repositories
  with their own Composer requirements, so a Core import cannot autoload there.
- **The Flow domain does not depend on messaging provider implementations.** Source: `conventions/queues.md`. Enforced: `tests/Architecture/MessagingBoundariesTest.php`.

## Rules

- **Landlord data is reached only through Tenancy.** Other domains depend on a contract from
  `Tenancy/Contracts`; `DB::connection('landlord')` stays inside Tenancy infrastructure. Source: `domains/tenancy/RULES.md`,
  `ARCHITECTURE.md` § Boundaries and dependency direction. Review only. Exception: only installation operator
  packages (SaaS, monitoring) may open `landlord`, for their own tables only, never for Core's; Plugin and Solution packages
  may not (`adr-20261005-extension-packages-own-landlord-tables`, amended 2026-10-08;
  `adr-20261023-operator-packages-own-landlord-tables`).
- **Controllers and jobs orchestrate; business logic lives in services and domain classes.**
  Domain services take collaborators through the constructor, never through `app()`,
  `resolve()` or global helpers; facades belong to infrastructure (providers, jobs, controllers,
  migrations, framework adapters). Source: `conventions/domain-code.md`. Review only, except
  the Flow runtime (`FlowRuntimeIsolationTest`).
- **Queues are separated by purpose.** Work goes to the queue named for it in
  `conventions/queues.md`; provider rate limits and backpressure are preventive. Review only.
  Note: `sync.external` is reserved — Horizon listens on it and the published docs describe it,
  but no job dispatches to it yet.
- **The admin UI language and the content language stay apart.** Staff-facing text uses Laravel
  lang files; text sent to contacts is resolved through `LanguageResolverInterface` and the content
  translator chain, never as a literal in a handler or sender; a button or select `value` is never
  translated. Source: `conventions/multilingual.md`, ADR-15. Review only.
- **A setting an operator or admin may change at runtime lives in the database and is managed from the admin.**
  A tenant's setting in the tenant admin, a platform-wide one in Core's platform settings, a package's in that
  package's own admin; `.env` keeps only secrets, Laravel and infrastructure settings and once-per-install values,
  and an `.env` value may only seed a stored setting's default. Binds Core and every package and Solution. Source:
  `adr-20261016-runtime-settings-in-database`, `conventions/runtime-settings.md`. Review only.
- **Published documentation lives in `docs/site/` and is not restated under `docs/`.** Source:
  `conventions/docs-layout.md`, `conventions/published-docs-updates.md`. Review only.
- **Architecture rules run through PHPStan, never as a PHPUnit directory.** A PHPat class runs
  only when registered in `phpstan.neon`, and `php artisan test tests/Architecture` reports
  success while checking nothing. Source: `.ai/rules/architecture.md`. Enforced:
  `tests/Unit/Architecture/RuleRegistrationTest.php`.
- **Core never depends on the Solution testing kit.** `testing/` (`Fapost\Testing\`) is autoload-dev and absent
  from production images; the kit depends on Core, not the other way round. Source: `domains/solution/OVERVIEW.md`.
  Enforced: `tests/Architecture/TestingKitBoundaryTest.php` (`App`, `Database`).
- **An outside author's pull request to Core or an Apache-2.0 package is merged only after its CLA check passes.** `CLA.md` gives the project the right
  to relicense a contribution; without a signature the code stays Apache-2.0 only, for good. The check ("Contributor
  licence agreement", `.github/workflows/cla.yml`) is deliberately **not** a required status of the `main` ruleset
  (owner decision, 2026-11-17): every pull request today is the owner's or an agent's under the owner's account
  (allowlisted), and an infrastructure failure of the check (`startup_failure`) blocked merges. Whoever merges — the
  owner or an agent — reads the check on a pull request by anyone not in the workflow's `allowlist` and does not merge
  it while the check is not green. Make it a required status again once outside contributors arrive. Connector repositories are MIT and have
  no CLA (`adr-20261118-connectors-licensed-mit`). Source: `CLA.md`, `docs/site/contributing/legal.mdx`. Review only.
