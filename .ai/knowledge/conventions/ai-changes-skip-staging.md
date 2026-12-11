---
id: convention-ai-changes-skip-staging
type: convention
status: active
domains: []
paths:
  - ".ai/**"
stages:
  - implement
  - consolidate
summary: A task that changes only files under .ai/ is promoted to main right after its staging pull request merges, without waiting for the owner's prepare-for-prod
---
# Changes under .ai/ go to main right away

## Practice

On the staging flow a task's pull request goes into `staging` and reaches `main` only when the
owner says "prepare for prod". A task whose change stays entirely inside `.ai/` is the exception:
its configuration, knowledge, specs, skills and Jig's own scripts have nothing to check on the
staging stand, so it does not wait there.

- Ship it as usual (`jig task ship`). Jig has no per-path route, so its pull request still goes
  into `staging`; merge that one at the task's git level.
- Then promote it at once with `jig task promote <id>`, without asking: the owner gave the
  "prepare for prod" for every such task in advance. The promote pull request into `main` is
  merged like any other the agent may merge.
- The exception holds only while every changed file is under `.ai/`. One file outside it
  (`AGENTS.md`, `CLAUDE.md`, `docs/`, code, CI) and the task waits on staging like any other.
- A task that changes `git.flow` or `git.staging_branch` themselves already goes straight into
  `main`: Jig sends it there on its own.

## Example

A Jig upgrade that touches only `.ai/scripts/` and `.ai/manifest`: shipped, its pull request into
`staging` merged, `jig task promote` run right after, and the promote pull request merged into
`main` the same session.

## Rationale

The staging stand exists to try a change the way a user meets it: the application, its images,
its migrations. `.ai/` is read by agents, not by the running application, and the stand cannot
show whether it is right. Holding such a change until the next "prepare for prod" would only
leave every new task branch, which is cut from `main`, working with the old process. The owner
decided this on 2026-12-11.
