---
id: feature-flow-logging-retention
type: feature
status: active
domains:
  - flow
paths:
  - app/Console/Commands/PruneFlowLogsCommand.php
  - app/Console/Commands/CreateNextFlowLogPartitionCommand.php
  - "app/Domains/Flow/Logging/**"
source: docs/platform/architecture/platform/11-logging-retention.md
summary: What flow_logs and analytics_events record, partition retention jobs, and what is not pruned or aggregated
source_hash: 1c6f6f938b6c9f2dc755348128dfd5f814672138
reviewed_at: 2026-11-30
---
# 11 — Logging and Retention

Linked source: [docs/platform/architecture/platform/11-logging-retention.md](../../../docs/platform/architecture/platform/11-logging-retention.md). The source owns its rules; this document only says when an agent
must read it.
