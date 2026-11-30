---
id: convention-solution-console-ui
type: convention
status: active
domains:
  - solution
paths:
  - "app/Domains/Solution/Console/**"
  - "app/Domains/Solution/Services/SolutionUi*.php"
  - app/Domains/Solution/Services/PublishedSolutionUi.php
  - "app/Http/Shell/Solution*.php"
  - app/Http/DataTable/SolutionColumns.php
  - "app/Http/Middleware/EnsureSolution*.php"
  - "resources/js/console/solutions/**"
  - "resources/js/console/shared/**"
  - "tests/Fixtures/Solutions/**"
  - config/solutions.php
  - docs/site/extending/console-ui.mdx
  - resources/js/pages/Errors/SolutionUnavailable.vue
summary: "How a Solution adds console UI: the ADR's MAY/MUST/MUST NOT boundary, boot()-only registration and the freeze flag, route groups and route-name ids, the publication allow-list, values() without a timeout"
reviewed_at: 2026-11-30
---
# Solution console UI

## Practice

A Solution adds to the console only through Foundation's `ConsoleExtensionsInterface` and a prebuilt
bundle (`adr-20261014-solution-console-ui`; published as docs.fapost.in `extending/console-ui`).
Everything here is `@experimental` in Foundation 0.15 and may change in a Foundation minor with a
changelog entry. The ADR's boundary, which this convention carries:

```
MAY:      register one application, context actions, shell elements, dashboard widgets,
          settings tabs, table columns against targets Core lists in Foundation;
          ship its own npm dependencies inside dist/; style its own components
MUST:     register from boot(); name every page/component <own id>::<Name>; put routes
          behind Core's `solution` group; authorize every route with its own policies;
          externalize vue, @inertiajs/vue3, @fapost/ui; declare the kit range it was built against
MUST NOT: bundle its own Vue/Inertia/kit; add global CSS or override kit classes;
          load code from another origin; rely on hiding in the browser for access;
          render a component of another Solution or of Core by import path
```

How Core holds it, and what a change to these files must keep:

- **Declarations only from `boot()`.** `SolutionServiceProvider` binds each Solution provider's `boot` method (a
  container method binding) to `SolutionBootGuard::boot()`, which opens the registry for one Solution id around the
  provider's own `booting()` callbacks and its `boot()`, closes it in `finally`, and only then runs its `booted()`
  callbacks; a call outside that window, or after `freeze()`, throws `InvalidConsoleDeclarationException`, which the
  guard turns into a degraded Solution with its declarations discarded (`adr-20261128-solution-boot-failure-isolation`). `AbstractSolutionServiceProvider::boot()` always runs `bootSolution()` inside that window, so
  Solutions declare in an overridden `boot()` after `parent::boot()` or in `bootSolution()`, never in
  `registerExtensions()`: Core calls it earlier (`adr-20261014-solution-actions-registered-per-process`),
  before any `enter`, so a console declaration there throws. The registry is frozen after
  the application boots unless `solutions.freeze_console_registry` is false; only `phpunit.xml` turns it
  off (tests register fixtures into a booted app). Never turn it off in a deployed config.
- **Names belong to the Solution.** Labels `<id>::…`, components `<id>::<Path>`, routes
  `solutions.<id>.…` — checked by the registry against the booting id. An application is keyed by the
  Solution id, so the ids `console` and `admin` (Core's applications, `CORE_APPLICATIONS`) are refused an
  application; reserving them in Foundation's manifest is task `foundation-reserve-console-app-ids`.
- **Routes only through `routes()`/`assistantRoutes()`.** `SolutionRoutes` adds the panel domain, the prefix
  `apps/<id>` or `assistant/{assistant}/apps/<id>`, the name prefix `solutions.<id>.`, the middleware group
  `solution` or `solution.assistant` (the `admin` stack, plus `ResolveCurrentAssistant` for the
  second, then `EnsureSolutionActive` and `EnsureSolutionPage`), and `can:<ability>` of the application.
  The Solution a request belongs to is read **from the route name** (`EnsureSolutionActive::solutionOf()`,
  also the rail's current application): a route in these groups without a `solutions.<id>.` name is a
  404. Keep the name, not the URL, as the source of the id.
- **Per request, the server filters.** `SolutionUi::isServed()` (active for the tenant ∧, when the Solution
  declares a UI, its bundle published ∧ fitting the kit, Vue and Inertia Core ships per `SolutionUiCompatibility`)
  and the Gate ability decide what reaches the props, the rail, the import map's page map and the routes; the
  client never filters for access. A link action's route takes `record`; `contact.row` gets an `hrefTemplate`
  with `__record__`. `SolutionUi` is `scoped` and memoizes per tenant id, as `ActiveSolutions` does: one scope
  can switch tenants (`runForTenant()`), and a question asked without a tenant answers nothing and is not
  remembered. Ask it inside the tenant, never outside a request expecting the last request's answer. The files
  under `public/solutions/` are the image's and static (the ADR rejects serving `dist/` through PHP); what is
  per tenant is the page map in `#fapost-solutions` and the Inertia version suffix.
  `tests/Feature/Console/SolutionUiPerTenantTest.php` pins it on two tenants in `host` mode.
- **Active but no longer fitting is marked, not hidden.** `SolutionUi::needsUpdate()` (active ∧ published ∧ a
  mismatch) is the one rule: the application stays in the switcher with `needsUpdate` and no menu (pins survive),
  and `EnsureSolutionActive` answers 503 with Core's `Errors/SolutionUnavailable` (`reason: update_required`) to a
  user the application's ability lets in — checked there, because the route's `can:` runs later — and 404 to
  anyone else. That page is Core's own answer, returned before `EnsureSolutionPage`, so it is not a "page outside
  its namespace" error. Never deactivate on a mismatch: the tenant's flows would stop (the ADR rejects it).
- **`values()` has no timeout.** `SolutionColumns` calls `ColumnValuesInterface::values()` once per page,
  synchronously; PHP cannot interrupt it. A throw or a non-scalar answer empties the column and logs; a slow
  one slows Core's table, which is why the docs ask for one batched query and no remote calls.
- **Publication is an allow-list.** `SolutionUiBundleReader::STATIC_EXTENSIONS` (js, mjs, css, map, woff,
  woff2, ttf, otf, png, jpg, jpeg, gif, webp, avif, ico) plus `fapost-ui.json` are copied; SVG and HTML
  never (script), other visible files stay behind with a warning, hidden paths silently. A file with PHP
  anywhere in its name (`x.php.js` — Apache's multiple extensions), a link leading out of the directory, or
  a bundle at the package root refuses the whole bundle. Widen the list only with a reason a file type
  cannot execute in the browser or on the server.
- **One Vue, one Inertia, one kit.** The import map points `vue`, `@inertiajs/vue3`, `@fapost/ui` and every
  subpath in `resources/js/console/shared/ui-surface.json` at Core's three shared entries, built with
  `preserveEntrySignatures: 'strict'`. That file is Core's copy of the installed package's `surface.json`
  (`ui-surface.test.ts` holds them equal); a subpath added in the package is public surface under the `0.x`
  rule of `adr-20261015-ui-kit-package-shape`, and reaches Core as a kit bump plus this copy; the shell and live updates are not in the kit at all (`resources/js/console`). Kit components carry no `<style>`: the import-mapped
  `ui` entry ships no CSS.

## Example

The fixture `tests/Fixtures/Solutions/Showcase` declares every point from `boot()` after
`parent::boot()`, routes of both kinds (`desk` repeats the menu entry's ability as `can:` middleware,
because hiding is no access check), and a hand-written `dist/` whose modules import only the three shared
specifiers; its CSS classes are prefixed `showcase-`.

## Rationale

Prebuilt bundles work without a rebuild only on a single Vue instance and a single kit; activation,
entitlement and permissions are known only on the server, so the browser renders what the server already
filtered. The publication directory is in the web root, so anything a server could execute, or a browser
could run as a document, must never reach it.
