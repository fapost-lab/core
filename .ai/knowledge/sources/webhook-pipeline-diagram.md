---
id: feature-webhook-pipeline-diagram
type: feature
status: active
domains:
  - flow
paths:
  - app/Domains/Flow/Routing/MessageRouter.php
  - app/Domains/Webhook/Jobs/IncomingMessageJob.php
source: docs/reference/diagrams/01-webhook-pipeline.md
summary: Sequence of an inbound webhook through the routing pipeline, lock and engine
source_hash: 0fa8cc0464c0d2f8ad68006bfaf8b044bab6bb9d
reviewed_at: 2026-11-30
---
# Webhook Pipeline: an incoming message

Linked source: [docs/reference/diagrams/01-webhook-pipeline.md](../../../docs/reference/diagrams/01-webhook-pipeline.md). The source owns its rules; this document only says when an agent
must read it.
