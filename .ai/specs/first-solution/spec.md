# First solution: what it takes to build a Solution, and the scaffold every Solution starts from

Depth: normal — the build itself is ordinary work; what needs deciding is the discipline it runs
under, what counts as a gap, and how a Solution is installed and started.

## Idea

Step 6 of the product roadmap, in the owner's words: "First solution built through the public
contracts only — no privileged access into the core, as an outsider would build it."

From the conversation of 2026-10-07:

- "On top of this Solution we must build a boilerplate for other developers."
- "We meant Solutions as independent apps on top of Core; Core is a communication tool, so a
  Solution may have its own tables, its own pages and so on."

Revised by the owner on 2026-11-30: the Feedback Solution, the subject chosen on 2026-10-07, is
dropped — "it can't be used as support, and as feedback and ideas it is a weak idea too; many
people simply won't write, look or vote". This spec keeps only what lets Solutions be built. The
outsider test it was meant to run is run by the Solutions actually being built and used
(`dacha-cooperative`, `web-widget`, `ai-solution`), not by a subject chosen for the test.

## Goal and problem

- Who is worse off without this, and how: every author of a Solution, starting with our own. The
  claim "this platform is easy to extend" was designed against an empty stub provider; without a
  way to install a Solution, a loop to develop one and a place where the gaps the real Solutions
  hit are written down and closed, each Solution rediscovers the same gaps, the extension
  documentation (step 7) describes contracts nobody has used, and a developer starting a Solution
  has nothing to start from.
- What is true when the work is done:
  - A Solution installs without touching Core's `composer.json` or rebuilding Core's front end —
    on a development checkout and on an image derived from Core's published image.
  - A Solution's author changes code and sees it in a running Core without a manual rebuild.
  - Every contract gap the Solutions in flight hit is written down in one place and is either
    closed in Foundation or the UI extension contract, consumed from the published packages, or
    closed by a written decision not to.
  - `artisan` in Core generates a new Solution package that installs and passes its own tests on
    the Core it was generated from, and Core's CI proves it on every run.

## What a Solution is here

A Solution is an independent application on top of Core, in its own Composer package: its own
domain, tables, migrations, pages, routes and permissions (as `GLOSSARY.md` already says). Core
is the communication platform it uses — staff identity and permissions, contacts, channels,
flows, the console's shell and kit. A Solution reaches Core only through Foundation contracts and
the UI extension contract; its own tables and pages are not gaps, a missing contract to Core is.

## Where the gaps come from

The Solutions being built are the test, and each of them exercises a different part of the
surface:

- `solution-hello-world` (done) — the smallest real Solution in its own public repository: one
  action and one prebuilt console page, installed through the composer overlay.
- `dacha-cooperative` — used by real people outside the team, in a domain that is not about
  communication: its own tables and money, a bot, a private package in the SaaS image.
- `web-widget` — a public unauthenticated endpoint per tenant, a settings page, a Solution that
  depends on a channel, files such as a logo.
- `ai-solution` — nodes and their handlers in the builder, background work on a queue of its own.

A gap is recorded when one of them hits it, not predicted ahead of the build: a gap list
assembled before the build is a guess.

## Stress test

- Hidden assumptions — "this holds only if …":
  - That the authors stay outside Core. Holds only if every gap is closed in Foundation or in the
    Solution; the moment a fix lands in Core "just for one Solution", the test stops being a test.
  - That the Solutions in flight between them cover the surface a scaffold should show. What none
    of them exercises stays out of the scaffold until a Solution needs it.
  - That the published packages and the local symlinks behave identically — an install from the
    published channel into a clean environment tests it.
- The main trade-off: building as a strict outsider is slower — every missing contract becomes a
  round trip through the Foundation repository instead of a quick Core edit — and that slowness is
  the measurement being taken.
- Failure modes — cause, what breaks, the signal that shows it:
  - A needed contract is missing and gets added to Core instead of Foundation — the dependency
    direction inverts and the next Solution cannot reuse it; the signal is a `use App\…` inside
    a Solution package.
  - A Solution reads Core models directly because a read contract is missing — it breaks on the
    next Core refactor; the signal is any Eloquent model from `App\Domains` inside the package.
  - A Solution works only against the development symlinks and not against the published
    packages — the signal is an install from Packagist that fails where `composer dev:link` passed.
  - The scaffold command rots — Core changes, generated packages stop installing, nobody notices
    until an outside developer does; the signal is a generated package that fails `composer
    install` or its own tests.
  - Gaps stay in the heads of the sessions that hit them — the next Solution and the docs repeat
    the search; the signal is a workaround in a Solution with no entry in the gap record.
- Other shapes considered, and why this one:
  - A subject chosen for the test (FaPost HR, then Feedback) — dropped by the owner: a Solution
    nobody uses finds the gaps of building, not of living with it, and costs a product nobody
    needs. The Solutions the owner wants are the test.
  - A showcase Solution written inside this repository — rejected: it proves nothing about the
    contracts, because everything is reachable from inside.
  - Waiting for an outside integrator to build the first one — rejected: it hands the gaps to the
    audience the platform is trying to win.

## Scope and non-goals

- In scope: installing a Solution without a rebuild (the prebuilt UI, the derived-image recipe);
  the development loop; the gap record fed by the Solutions in flight and the contract additions it
  leads to, made in the Foundation repository and the UI extension contract; the scaffold command
  in Core and its CI check.
- Not doing: any particular Solution — each has its own spec; selling Solutions or their
  commercial packaging; the marketplace that distributes them (step 8); changes to Core that serve
  one Solution rather than the contract.

## Decisions

- **No subject of its own** (owner, 2026-11-30) — the Feedback Solution and everything built for
  it (the widget, the tenant's and the FaPost team's sections, the shared board and its receiver
  mode) are dropped; the Solutions in flight are the test. Rejected earlier: FaPost HR (2026-10-07).
- **Solutions are independent applications on top of Core** — own tables, pages, routes and
  permissions are normal, not gaps; only a missing contract to Core is a gap.
- **The boilerplate is a generator command in Core** (owner: "when Core updates, the template
  updates with it and stays up to date") — `artisan` generates a Solution package with one example
  of each extension point the Solutions in flight proved, tests and CI. Core's CI generates a
  package with the command on every run, installs it and runs its tests, so a Core change that
  breaks the template fails Core's own build. It starts from what Hello World proves and grows as
  the other Solutions prove more. A command updates only new Solutions; existing ones follow the
  changelog. — rejected: a template repository derived from one Solution (it ages separately from
  Core); rejected: an existing Solution as the template (everyone starts from someone else's
  business logic).
- **A Solution installs without touching Core's `composer.json` or rebuilding Core's front end**
  (owner, 2026-10-07: "for the first author to appear, everything has to be ready and convenient
  from the start"):
  - PHP through the existing composer overlay (`composer.overlay.json`, `tools/composer-overlay.php`);
    a self-hoster on the published images builds a derived image — `FROM` Core's image plus the
    overlay, `composer install`, no Node — from a documented recipe in one command.
  - The UI ships prebuilt: the Solution's package carries ES modules, CSS and a manifest in
    `dist/`, built by the author with FaPost's Vite preset (`@fapost/vite-plugin-solution`, set up by
    the scaffold). The preset externalizes `vue`, `@inertiajs/vue3` and `@fapost/ui`, records the
    kit range the Solution was built against, bundles the Solution's own npm dependencies, and
    turns Tailwind's preflight off so the Solution cannot restyle Core.
  - Core maps the shared modules through an import map to its own chunks (one Vue, one kit),
    resolves Inertia pages named `<solution>::<Page>` from the Solution's manifest, and publishes the
    Solution's assets with a PHP command at install.
  - Compatibility is checked, not hoped for: a Solution whose kit range does not match Core's kit
    is not activated, and the activation screen says why.
  - Rejected: a full rebuild of Core's front end at install (ADR-06's original stance) — every
    install needs Node and a Vite build, a Solution's own npm dependencies have nowhere to be
    declared, and a Solution's build error breaks Core's build. Cost accepted: `@fapost/ui` becomes
    a runtime interface whose semver must hold strictly from its first published version, and
    Tailwind utilities are partly duplicated between Core's and a Solution's CSS. Recorded in
    ADR `20261014-solution-console-ui`. Plugins still ship no Vue.
- **Gaps are recorded as they are hit**, by the task that hits them, not in a phase after the
  builds.
- Carried over: a Solution lives in its own repository, installed as a package; no `App\…`
  imports; contract changes go into the Foundation repository.

## Open questions

- How a Solution is developed against a running Core — a watch build of `dist/` that Core picks up,
  or a dev server Core proxies; the convenience the owner asked for depends on it.
- Whether the gap record is a document in this repository or issues in the Foundation repository.
- Which Solution's experience the extension documentation's worked example follows, now that
  Feedback is gone (`extension-docs` named it).

## Assumptions left untested

- That the extension points the Solutions in flight need are contract additions, not hacks for
  one Solution; a second Solution needing the same point tests it.
- That the published packages and the local symlinks behave identically — an install from the
  published channel into a clean environment would test it.
