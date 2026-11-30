---
id: convention-solution-gap-record
type: convention
status: active
domains:
  - solution
paths:
  - "packages/solution-*/**"
  - "packages/fapost-foundation/**"
  - docs/platform/solution-gaps.md
summary: A task that finds a missing Solution contract or seam appends an entry to docs/platform/solution-gaps.md in the same change, and updates its status when it closes one
reviewed_at: 2026-11-30
---
# Solution contract gap record

## Practice

A task that, while building, installing or running a Solution (or changing a Foundation contract for one),
finds a missing contract or seam appends an entry to `docs/platform/solution-gaps.md` in the same change. That
means it read a Core file to learn how something works, worked around a contract, or needed a contract
Foundation lacks. Each entry carries the needed contract, where it was hit (`hit by task <id>` or
`named in spec <id> (design)`), the workaround, the Core files consulted, and a status. Take the next free id;
never renumber.

A task that closes a gap (a Foundation release, a Core pull request, a kit release) updates that entry's status
in the same change, using the vocabulary in the document.

What does not count: a Solution's own tables, pages, roles and permissions; bugs in Core; a token in a build
recipe. A workaround in a Solution with no entry is the failure this record exists to catch (the `first-solution`
stress test).

## Example

`solution-dev-loop` found that a rebuilt bundle was not served until `platform:update` ran (G25, closed by
`solutions:watch` in Core #566), and that the preset wrote `fapost-ui.json` before the modules (G26, closed in
`@fapost/vite-plugin-solution` 0.1.2). Each went in as an entry, and the status moved to closed in the change
that fixed it. G23 (publishing console UI when the image is built without a database) was recorded as `open — fix in flight`
while `solutions:publish` was on its task branch, and moved to `closed — Core #570` once it merged.

## Rationale

Gaps left in the heads of the sessions that hit them are rediscovered by the next Solution and again by the
extension docs. One record in the repository, routed by `jig context` to tasks that touch Solution packages and
Foundation, is what the contract additions of `first-solution` phase 1 are taken from: an addition nobody
recorded a need for is a guess. The spec left open whether the record is a document in the repository or issues
in the Foundation repository; it is a document here because that is reversible and it stays next to the
knowledge that routes to it.
