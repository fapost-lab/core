---
id: adr-20261128-solution-boot-failure-isolation
type: adr
status: accepted
date: 2026-11-28
domains:
  - solution
  - flow
paths:
  - "app/Domains/Solution/Providers/**"
  - app/Domains/Solution/Services/DegradedSolutions.php
  - app/Domains/Solution/Services/ActiveSolutions.php
  - "app/Infrastructure/Solution/**"
  - app/Domains/Flow/Contracts/SolutionAvailabilityInterface.php
summary: "A Solution whose provider throws in register, extensions or boot is degraded in that process alone (DegradedSolutions via ActiveSolutions, not stored): its registrations are withdrawn, its console declarations dropped, calls and nodes answer solution_degraded, its triggers do not fire, its jobs are postponed up to 48 times; the screen and solutions:list show it and platform:update phase 2 refuses it"
---
# A Solution whose provider throws at boot is degraded in that process alone; the install keeps running and `platform:update` still refuses it

Amends `adr-20261014-solution-actions-registered-per-process`, `adr-20261113-solution-node-types-and-state-namespace`,
`adr-20261127-solution-chat-commands` and `adr-20261116-solution-tenant-migrations` (a degraded Solution's migrations do
not run, below): their "any violation is an exception at boot" / "fails the boot" and the consequence "a registration violation in any
installed Solution stops every process" no longer hold for a Solution. Also extends `adr-20261116-solution-jobs`: a
degraded Solution's job is postponed, not run.

## Context

Phase 4 of `solution-activation-lifecycle`: a broken or failing Solution must degrade only itself. Until now any throw
from a Solution provider — `registerBindings()`, `registerExtensions()` (the registrar's refusals included) or
`bootSolution()` — stopped every web request, worker and artisan command, because Laravel boots every provider in
one walk and Core let the exception through on purpose (the 2026-10-14 ADR named this alternative and deferred it to
this phase). `platform:update` is run by the operator, not by the container entrypoint, so a broken package can reach
running processes. The behaviour (what isolates, `solution_degraded`, triggers only, jobs postponed, not stored) was
decided at the gate of task `solution-boot-failure-isolation`, 2026-11-28 (owner, the five recommended answers). The
mechanism (a method binding on `boot`, withdrawal by owner) was chosen during implementation in place of the design's
wrapper provider and buffered registrar, for the reasons under Alternatives.

## Decision

- **What isolates:** everything a Solution's provider throws, in three phases (`SolutionBootPhase`): `register`
  (try/catch around `$app->register()`), `extensions` (try/catch per Solution in `registerExtensions()`, so one
  Solution's refusal does not skip the next) and `boot`. A connector's exception and Core's own still stop the process.
- **Boot phase mechanism:** Laravel's `bootProvider()` calls `boot()` through the container, which honours a method
  binding; `SolutionServiceProvider` binds `<provider class>@boot` to `SolutionBootGuard::boot()`, which looks up the
  Solution by provider instance (`WeakMap`, two Solutions may share a class), skips a Solution already degraded, and
  runs inside the console registry's `enter()`/`leave()` (in `finally`) the provider's own `booting()` callbacks (taken
  from it after its `register()` and again after its `registerExtensionsWith()`, plus any a `booting()` callback adds)
  and the real `boot()`; after `leave()` it runs, still guarded, the `booted()` callbacks
  (taken from it before Laravel would run them, again until none is left, since one may add another), so a console declaration from one is refused as the console contract
  says and degrades the Solution. A Solution that failed runs none of its `booted()` callbacks. On a throw it withdraws the Solution's registrations and drops its console declarations
  (`ConsoleExtensionRegistry::discard()`). `getProvider()` keeps returning the real provider. A closure the provider
  hands to the application (`$this->app->booted(...)`) is out of reach and still stops the process if it throws.
- **Nothing half-registered:** on a failure in the extensions or the boot phase, `SolutionRegistrarFactoryInterface::withdraw()`
  removes every entry the Solution owns from `ActionHandlerRegistry`, `NodeHandlerRegistry`, `TriggerTypeRegistry`,
  `CommandActionTypeRegistry`, `SolutionCommandRegistry` and its `StateNamespaceRegistry` namespace (`forgetOwner()` / `forgetSolutionNamespace()`, refused once frozen).
  The registries freeze only once the application has booted, so they are still open in the boot phase. Its console
  declarations are dropped in both phases. So the builder's palette, publish validation and trigger hints never build a
  degraded Solution's handlers or types: they are gone.
- **Degraded is per process, not stored:** `DegradedSolutions` (process singleton, like the catalog; written only while
  booting) keeps the first failure per Solution: phase, exception class, message cut to 500 characters, the exception
  for the report. It is read through `ActiveSolutions` (`isDegraded()`, `bootFailureOf()`, `bootFailures()`, the last for
  `platform:update` and the boot's own report). `ActiveSolutions` excludes a degraded Solution from `ids()` for every tenant and answers
  `isDegraded()`/`bootFailureOf()`; it stays the one reader of "may it run" (RULES.md). `SolutionActivationStatus`
  keeps `active|inactive`.
- **Runtime answers:** Flow's `SolutionAvailabilityInterface::isDegraded()` is asked before `isAvailable()`: a `call`
  (`HandlerTransport`, so the builder's test call too) and a Solution node (`FlowEngine`) take the `error` handle with
  `solution_degraded` (`solution_degraded: <id>` in the flow log); `FireRegisteredTriggerJob` starts nothing
  (`flow.trigger.solution_degraded`). Since its entries are withdrawn, an unregistered action id, dotted node type or
  trigger type whose prefix (the part before the first dot) is a degraded Solution's id answers the same way; `isReady()` is not asked, so no preparation is queued. A Core-triggered flow that
  holds the Solution's steps starts and takes the `error` handle there, as for deactivation (2026-10-14); the flow graph
  is not scanned at session start. Running sessions finish the same way.
- **Migrations:** none run for a degraded Solution. `SolutionActivator::activate()` stores the intent and skips
  `SolutionSchemas::bringCurrent()`; `solutions:migrate` skips it with a `- <tenant> <id>: skipped` line (exit unchanged);
  `PrepareSolutionSchemaJob` returns on a worker it is degraded on. A healthy process catches up: `solutions:migrate`
  (and so `platform:update`) keeps stored-active Solutions current, and a refused step queues the preparation.
- **Chat commands:** `CommandMatcher` asks `isAvailable()`, false for a degraded Solution, so its commands and the
  tenant commands of its action types do not match and the text goes on to the flow.
- **Jobs:** `RunsSolutionJob` postpones a degraded Solution's job by a minute while it would be active for the tenant
  (`ActiveSolutions::isActiveOnceBooted()`), counting towards the existing limit of 48 postponements, then drops it with
  a warning; a job of one the tenant turned off is dropped at once, as before.
- **Not a sandbox:** "runs nothing" means Core dispatches nothing to it. Laravel-level side effects its provider made
  before throwing (bindings, routes, listeners, commands) stay for the life of the process.
- **Visible:** the activation screen card has `degraded: {phase, reason, on}` (badge "Failed to load", the reason, and
  Turn off while the tenant has it on or it is granted); `solutions:list` shows `degraded` and the error. Both are the
  view of the process that serves them (web, CLI).
- **Reported:** `SolutionBootFailedException` (the provider's exception as previous) through `report()` after boot, at
  most once per Solution, phase and error every 10 minutes (`Cache::add`), since PHP-FPM boots on every request; a
  failing cache or reporter never stops the boot.
- **Deploy still refuses:** `platform:update` phase 2 (boot validation) exits 1 on any degraded Solution
  (`<package>: boot failed (<phase>): <class>: <message>`), before any migration; `--validate-only` too.

## Alternatives

- Store degraded in each tenant's `solution_activations` (the enum's earlier docblock): a boot has no tenant, writing
  every tenant's schema per FPM request is out of the question, a fix would need cleanup, and web and worker may boot
  differently.
- Only runtime exceptions isolate, registrar violations stay fatal: a running install would still go down for a package
  `platform:update` already refuses.
- Reuse `solution_inactive`: the author could not tell "broken here" from "turned off".
- Scan the flow graph at session start and refuse flows holding the Solution's steps: work on the hot path and a
  different rule from deactivation.
- Drop a degraded Solution's jobs at once: lost work, when the next deploy usually fixes it.
- A wrapper provider registered instead of the Solution's: `getProvider()`, the testing kit and `instanceof` checks
  would break. Subclassing `Application` to catch `bootProvider()`: a change to `bootstrap/app.php` for one place.
- Buffering registrations in the registrar and committing at the end: duplicates every registry check; withdrawing by
  owner reuses them.

## Consequences

- Easier: a broken or misconfigured Solution takes down only itself; the operator sees which one and why on the screen,
  in `solutions:list`, in the log and at `platform:update`.
- Harder: an exception in a Solution provider no longer stops anything, so the log and `platform:update` are where it
  is found. "Runs nothing" covers what Core dispatches to the Solution (actions, nodes, triggers, jobs, console
  declarations); what the provider set up in Laravel itself before it threw — container bindings (an override of a
  Core contract included), routes loaded with `loadRoutesFrom()`, event listeners, commands — stays in that process,
  because Laravel has no way to take it back.
- The guard relies on Laravel's `bootProvider()` calling `boot()` through `$app->call()`, which honours method
  bindings; `SolutionRegistrationBootTest` fails if a framework upgrade changes that.
- To maintain: anything new that runs a Solution's code asks `SolutionAvailabilityInterface::isDegraded()` (or
  `ActiveSolutions`) first, and a lookup of a name no registry knows asks `DegradedSolutionPrefix::of()` before answering
  "not found"; a new registry a Solution writes into needs a `forgetOwner()` and a line in `withdraw()`.
  `solution_degraded` is a flow-facing error code: after release, removing it needs a deprecation.
- Reversal: revert the code; nothing is stored and Foundation is unchanged.
