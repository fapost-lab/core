# Roadmap — First solution: what it takes to build a Solution, and the scaffold

Destination: a Solution installs without a rebuild of Core and is developed against a running
Core; every contract gap the Solutions in flight hit is recorded and closed outside Core; and a
command in Core generates a new Solution which installs and passes its tests.

## Phase 0 — Solutions plug in without a rebuild

Goal: installing a Solution is a composer overlay and nothing else. Done when: a fixture Solution
with a prebuilt page is installed into an image derived from Core's published image with no Node
and no change to Core's files, activated, and its page renders inside the console's shell on
Core's Vue and kit.

- [x] `vite-plugin-solution` — Prebuilt Solution UI, the author's half — the npm Vite preset for Solutions
      (`@fapost/vite-plugin-solution`), building against the extracted `@fapost/ui`, and the
      kit-range check that refuses activation on a mismatch, with `composer/semver` added to
      Core's `require` for it (approved by the owner, 2026-10-14); the run-time half (import map,
      `<id>::<Page>` resolver, asset publishing) moved to ui-foundation's extension contract
      (owner, 2026-10-14) (after: ui-foundation's kit extracted — authors build against the
      published `@fapost/ui`; after: ui-foundation's extension contract — the run time the preset
      builds for)
- [x] `hello-world-solution` — Hello World, the smallest real Solution in its own public repository
      (`fapost-lab/solution-hello-world`): one action, one console page from a prebuilt `dist/`,
      installed by the composer overlay and tested inside Core; the demo the Extending docs point
      to, and the candidate fixture for this phase's done-when (owner, 2026-10-16)
- [x] `solution-derived-image` — The derived-image recipe — `FROM` Core's image, the overlay, `composer install`, assets
      published; documented for self-hosters and used by the SaaS (after: prebuilt Solution UI —
      the recipe has no Node step only because of it)
- [x] `solution-dev-loop` — The development loop — a Solution rebuilt on save and picked up by a running Core (after:
      prebuilt Solution UI)

## Phase 1 — The gaps become contract work

Goal: what the Solutions in flight hit is fixed where it belongs. Done when: each gap that
`dacha-cooperative`, `web-widget` and `ai-solution` recorded is either a merged Foundation or
UI-contract change or a written-down decision not to close it, and a Solution installs from the
published packages into a clean environment as it did against the development symlinks.

- [x] `solution-gap-record` — The gap record — one place where every missing contract, workaround and consulted Core
      source file is written down by the task that hit it, which step 7 can be written from
      (after: nothing — it starts with the next gap a Solution hits)
- [ ] fog: the contract additions — what the gaps call for, made in the Foundation repository and the UI
      extension contract, consumed by the Solutions from the published packages rather than the
      development symlinks (after: the gap record — an addition nobody recorded a need for is a
      guess)
- [ ] `solution-published-install` — An install from the published channel — a Solution installed from Packagist and the
      published `@fapost/ui` into a clean environment, with no `dev:link`, in CI (after: the
      derived-image recipe — the clean environment it installs into)

## Phase 2 — The scaffold

Goal: a developer starts a Solution in one command, on a template as current as Core. Done when:
the command generates a package that installs into Core and passes its own tests, and Core's CI
proves it on every run.

- [ ] `solution-scaffold-command` — The generator command — a Solution package with what Hello World proves (manifest, an
      action, a prebuilt console page, the Vite preset, tests and CI), installed through the
      overlay (after: the development loop — the generated package comes with it set up)
- [ ] `solution-scaffold-ci` — The scaffold in Core's CI — Core's CI generates, installs and tests a fresh package on every
      run (after: the generator command)
- [ ] fog: the scaffold grows with the contracts — one example of each extension point a Solution
      in flight proved (an application with pages, a shell slot, a contextual action, an event into
      a flow, a node with its handler, a tenant migration, a permission), added as each is proved

## Waves

0. The derived-image recipe; The development loop
1. The gap record; An install from the published channel; The generator command
2. The scaffold in Core's CI

<!--
Rules (jig-idea §8):
- An item is a finished slice that makes the product noticeably better, never a layer.
- A dependency without a one-line reason is not a dependency.
- A `task-id` appears when the item's task is filed; `[x]` is set when that task is closed.
- `fog:` items are not split or sized; they become real items once the fog lifts.
- No dates, no point estimates: order is the priority.
- `jig spec list` counts checkbox lines only: `[x]` done, a leading backticked task id
  followed by a dash (`—` or `-`) filed, a leading `fog:` fog. Keep waves as a numbered list.
-->
