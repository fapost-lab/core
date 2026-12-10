# 06. Flow validation

How a flow definition is checked before it can run. Validation is split across three layers with
different failure shapes; do not assume a rule from one layer holds in another. The structural graph
checks run inside `ValidateFlowService::execute()`, so a graph they reject cannot be published and is
reported by the builder's Validate button.

| Layer | Class | Failure shape | Wired into |
|---|---|---|---|
| Structural graph check | `App\Domains\Flow\Validation\FlowGraphStructureValidator` | returns a list of `FlowValidationErrorDto`, never throws | called by `ValidateFlowService::execute()` (so by validate and publish, not by save-draft), and by `php artisan flow:audit-graph` |
| Builder validation | `App\Domains\Flow\Services\ValidateFlowService::execute()` | returns `FlowValidationResultDto` with a list of `FlowValidationErrorDto` (`path`, `code`, `message`) | `POST .../validate` (`BuilderFlowController::validate`) and `PublishFlowService` |
| Publish-time checks | `App\Domains\Flow\Services\PublishFlowService::execute()` | throws `FlowValidationException` carrying the DTO errors | `POST .../publish` |

## When validation runs

- **Save draft** (`BuilderFlowController::saveDraft` -> `SaveDraftService`) deliberately runs **no**
  flow validation. Drafts may be empty or half-edited; the only failures are an optimistic-lock
  conflict (409), an unparseable trigger list (422, path `triggers`), and request validation (422: `draft_version` and
  `definition` are required). There are no "warnings" on save.
- **Validate** is an explicit author action. It runs `ValidateFlowService` on the posted definition
  and trigger list (`triggers`; without one, the draft's) and returns every error at once.
- **Publish** runs `ValidateFlowService` again on the stored draft and the triggers it makes live inside the publish transaction
  (after stripping builder-only annotation nodes and denormalising loop iterator names). Any error
  aborts the publish with `FlowValidationException`.

Edges in a stored definition use `from` / `to` / `handle`. `ValidateFlowService` and the engine's
`FlowGraphResolver` use that shape.

## `FlowGraphStructureValidator` (DTO errors)

`validate(nodes, edges)` takes the stored shape (`{from, to, handle}` edges, `handle` defaulting to
`default`), strips annotation nodes the way publish does (a comment between two steps bridges the
chain), and returns every problem it finds:

| Code | Rule |
|---|---|
| `duplicate_node_id` | two nodes share an id |
| `edge_unknown_node` | an edge's `from` or `to` is not a node |
| `duplicate_edge_handle` | two edges leave one node on the same handle |
| `entry_node_count` | not exactly one node without an incoming edge (same rule as `FlowGraphResolver::resolveEntryNode()`, so a loop back-edge to the entry node counts as "no entry") |
| `orphan_node` | a node is not reachable from the single entry (only checked when there is exactly one) |
| `variable_contract_conflict` | `input`, `send_message` or `assign` mixes the new variable shape with the legacy one |
| `variable_contract_invalid`, `variable_contract_invalid_operation`, `variable_contract_duplicate_target` | a variable has a name but does not construct a valid `Variable` (unknown storage, no storage, reserved name, a group on a session variable); an `assign` operation is malformed, has no name / storage, or repeats a `(storage, group, name)` target |
| `branch_rules_*` | a branch rule is not an object, or its `left` has an unknown `ref`, a missing name / source / field, or a source outside `contact`, `rag`, `call`, `system`, `flow`, `module.*` |

A variable object **with no name** is "no save target", not an error, for `input`, `send_message`, `ask_person` and
branch rules: the runtime reads it that way (`Variable::tryFromArray()` returns `null`) and the builder
keeps `{type, storage}` defaults in a draft the author has not filled in. An `input` without a target is
`input_missing_save_target` in `ValidateFlowService`. An `assign` operation without a name or storage
throws at runtime, so it stays invalid.

An empty flow (no nodes) has no entry node and is refused with `entry_node_count`, as the runtime would
refuse to start it. A new flow is created with an `end` node, so only a hand-emptied canvas is affected.

Checks that stay in `ValidateFlowService` are not repeated: node type and version, required config,
the `input` save target and the minimum of one branch rule.

`php artisan flow:audit-graph [--tenant=slug] [--json]` runs it over every active published definition
and every non-empty draft of each active tenant, and prints the findings. Run it before upgrading to a
release that enforces these checks: a flow it reports as a definition is already active and would be refused
on its next publish. Findings never change the exit code (it is a report, not a gate); it exits non-zero only when the audit could not run: an unknown `--tenant` slug, or a tenant that failed. Published definitions are checked as stored; drafts have annotation nodes stripped first.

## `ValidateFlowService` (DTO errors)

Annotation nodes (`comment`) are exempt from node-level checks. Per node:

| Code | Rule |
|---|---|
| `invalid_node`, `invalid_node_id` | node payload is an object with a non-empty id |
| `invalid_handler_reference`, `unknown_node_type` | `type` / integer `version` are valid and `type@version` is registered |
| `invalid_config`, `missing_config_field` | `config` is an object; every field in the handler's `configSchema()['required']` is present |
| `unknown_output_target` | an entry in `outputs` points at an existing node |
| `branch_rules_missing` | `branch` (or legacy `condition`) defines at least one rule |
| `invalid_module_reference`, `unknown_module_accessor` | `module.*` references resolve to a registered data accessor |
| `legacy_media_field`, `media_file_not_found` | `send_message` media uses `media_file_id` pointing at an existing media file |
| `emit_event_missing_type`, `emit_event_template_in_type`, `emit_event_invalid_type` | `event_type` is a literal made of alphanumerics, underscores and dots |
| `reserved_event_name` | `event_type` does not start with `core.`: that namespace is Core's (`CoreEventCatalog`) |
| `end_invalid_status` | `end.status` is a valid `EndStatus` |
| `rag_missing_knowledge_base_id`, `rag_template_in_knowledge_base_id`, `rag_missing_provider`, `rag_missing_query` | `rag_query` has a literal knowledge base id, a provider and a query template. The knowledge base is **not** looked up |
| `input_missing_save_target` | `input` has a `variable.name` (or legacy `save_to`) |
| `subflow_missing_flow_id`, `subflow_template_in_flow_id`, `subflow_invalid_timeout` | `subflow.flow_id` is a literal; `timeout` is an ISO 8601 duration |
| `subflow_invalid_flow_version`, `subflow_pinned_version_missing` | `subflow.flow_version`, when set, is a positive whole number naming a version the target flow published (path `nodes.<id>.config.flow_version` for the second) |
| `subflow_invalid_input_mapping`, `subflow_invalid_output_mapping` | `SubflowMappingValidator`: `input_mapping` / `output_mapping`, when set, is an object of name to value |
| `subflow_invalid_input_name`, `subflow_invalid_output_name` | an `input_mapping` / `output_mapping` key is not a valid session variable name (an identifier, not reserved, no `flow.` prefix) |
| `subflow_invalid_input_value`, `subflow_invalid_output_source` | an `input_mapping` value is not a string; an `output_mapping` value is not a valid session variable name |
| `subflow_target_is_template` | `subflow.flow_id` does not name a flow template (path `nodes.<id>.config.flow_id`): a template never starts on its own, it is placed with a template node |
| `start_flow_template_in_flow_id`, `start_flow_target_unknown` | `start_flow.flow_id` is a literal naming a flow (not a template) of the caller's assistant (path `nodes.<id>.config.flow_id`); the assistant is the one passed, else the caller's draft's. Skipped without the call-graph validator |
| `form_unknown` | `FormReferenceChecker` (path `nodes.<id>.config.form_id`): a `form` node's well-formed `form_id` names a form of the flow's assistant — the one passed, else the flow's draft's; a missing form and another assistant's read alike, since forms are read only through their assistant. Skipped when no assistant is known or the checker was not injected; an empty or malformed id is `FormNodeHandler::validate()`'s `form_required` / `form_id_invalid` |
| `contact_mapping_file_field` | `FormReferenceChecker` (path `nodes.<id>.config.contact_mapping.<field id>`): a `form` node's `contact_mapping` names no `file` field of its form — a file answer is never written to the contact profile. Read only for a form of the flow's assistant (the same read as `form_unknown`), so a missing or another assistant's form reports `form_unknown` and nothing about its fields; skipped when no assistant is known. A flow published before is guarded at runtime: `form@2` skips a file answer |
| `addressee_required`, `addressee_kind_unknown`, `start_flow_invalid_busy_window` | `StartFlowNodeHandler::validate()`: the addressee is required and of kind `contact`; `busy_window_minutes` is a whole number from 0 to 1440 |
| `loop_invalid_iterator_name`, `loop_reserved_iterator_name`, `loop_count_exceeds_budget` | iterator name is an identifier and not one of `id, language, meta, tenant_id, external_id`; a literal count above `flow.execution.max_loop_iterations` (default 1000) is rejected |
| `loop_iterator_variable_conflict`, `loop_count_not_numeric` | `LoopConfigChecker` (path `nodes.<loop>.config.iterator_name` / `.config.count_source`): no node writes a session variable named like a loop's `iterator_name` or `{iterator_name}_total` (the `_total` name is checked for counted loops only; a legacy `save_to` / `save_response_to` string counts as a write); a counted loop's literal `count_source` is a number (a numeric string counts) |
| `list_max_size_invalid` | `ListSizeChecker` (path `nodes.<node>`): a list variable's `properties.max_size` is a whole number from 1 to 1000 and is set only on a list saved to the contact |
| `variable_path_conflict` | `VariablePathConflictChecker` (path `nodes.<first writer of the single value>`): one state path is written as a single value by one node and as a group by another (`contact.profile` and `contact.profile.name`; legacy `flow.a` and an `assign` key `a.b`). Covers `input`, `send_message`, `ask_person` (`save_to_variable`), `assign` (variable contract and legacy `target` + `key`), `call` (`save_to_variable`, `save_response_to`, `result_mapping`), `subflow` `output_mapping` keys, the legacy `save_to` string and a `loop`'s counter (`flow.<iterator>` and, for a counted loop, `flow.<iterator>_total`). Session and contact are separate namespaces; only writes are compared. The runtime guard stays |
| `loop_end_missing_loop_node_id`, `loop_end_invalid_loop_node_id` | `loop_end.loop_node_id` references an existing `loop` node |

Graph-level checks (need `edges`):

| Code | Rule |
|---|---|
| `end_node_has_outgoing_edge` | an `end` node is terminal |
| `loop_nested_not_allowed`, `loop_missing_loop_end` | no nested loops; every loop reaches its `loop_end` |
| `keyboard_node_must_be_terminal` | a `send_message` with `content_type = text_with_keyboard` has no `default` successor and is the last root in its sequence |
| `orphaned_button_edge` | a non-default edge from `send_message`, or any edge from `ask_person` other than its `timeout` and `error` handles (`default` or no handle included: `ask_person` has no default branch), matches an existing button id of that node exactly (case-sensitive) |
| `button_value_type_mismatch` | a button value matches the declared `save_to` variable type |
| call-graph codes (`CallGraphViolation::$code`) | subflow cycles and depth over the limit, via `CallGraphValidator`; skipped when no flow id is known |

Trigger checks, per trigger of the list, at `triggers.<id>.…` (`triggers.<index>` for an entry without an id):
`invalid_trigger`, `invalid_trigger_type`, `invalid_trigger_active_flag`, `invalid_trigger_priority`,
`invalid_trigger_config` (delegated to `FlowTriggerConfigValidator`; a schedule's cron that is neither five valid fields nor a
macro (`@hourly`, `@daily`, ...) is `invalid_schedule_cron` at `triggers.<id>.config.cron`, a time zone outside the IANA list `invalid_schedule_timezone` at
`triggers.<id>.config.timezone`, `adr-20261123-flow-schedule-trigger`), `duplicate_exact_trigger_keyword` (against other
flows' live triggers), `missing_event_trigger_selection`, `unknown_event_trigger_selection`; the id — it becomes the
`flow_triggers` primary key — `invalid_trigger_id` (not UUID-shaped), `duplicate_trigger_id` (twice in the list),
`trigger_id_taken` (a live trigger of another flow); `duplicate_event_trigger` for two event triggers on one event
(`adr-20261119-flow-triggers-in-definition-live-on-publish`); and for an event trigger's `assistant_filter`,
`assistant_filter_on_core_event` (a Core event has no source assistant) and `unknown_assistant_filter` (an id that is
not an assistant of the tenant), at `triggers.<id>.config.assistant_filter`.

Expression engine: the flow is checked with the engine it uses — the draft's (`flow_drafts.expression_engine`) on
validate and publish, the active definition's snapshot on a republish by a template. An id `ExpressionEngineRegistry`
does not know is refused with `expression_engine_unknown` (path `expression_engine`)
(`adr-20261119-expression-engine-chosen-per-flow`).

Contact context (`ContactContextChecker`, code `node_needs_contact`, path `nodes.<id>`): when any trigger of the flow,
active or not, gives no contact — `schedule`, `webhook`, `api`, or `event` on a Core event (`TriggerContactContext::givesContact()`) — no node may need
one. The triggers are the list being validated or published; without a list, the flow's live triggers. No trigger at
all means a contact. A node needs a contact when its handler declares `NodeContextRequirement::Contact` or declares
nothing (Foundation's `DeclaresContextRequirementInterface`, which a Solution's handler may implement too), or when its config reads `contact.*` or
`module.*` (a reference of the flow's expression engine — a `{{…}}` placeholder of `template` —, a bare path, a `source` operand), uses a variable with `storage: contact`, or is a
legacy `assign` to the contact. Core handlers declaring `any`: `branch`, `delay`, `assign`, `end`, `loop`, `loop_end`,
`template`, `template_output`, `webhook_response`, `start_flow` and `ask_person` (they name their own contact or need
none), `call` (its `CallContext::$contactId` is `null` without a contact); every other Core node
needs a contact — `subflow` (its target is not followed) included. A `send_message` whose `addressee` names a contact,
tags or a segment (`NamesOwnRecipientInterface`, Core-only) is not refused for its type, though its config is still checked for
contact reads. A template's publish republishes its hosts, so it is refused (`template_breaks_flow`) when a host
with such a trigger would get a contact node.

There is **no** requirement that a flow contains an `end` node and no check that a knowledge base
exists. The entry-node and orphan checks are `FlowGraphStructureValidator`'s, called from the end of
`execute()` on the nodes and edges it was given, so their errors come back in the same list.

### Warnings

`FlowValidationResultDto::$warnings` holds advice that never affects `valid` and never blocks publishing.
They are produced on the builder `validate` endpoint only (it passes the draft's assistant id to
`ValidateFlowService::execute()`); `PublishFlowService` ignores them. `ChannelCapabilityChecker` emits
`channel_lacks_capability` (path `nodes.{id}`), one per node and capability, naming every channel type of the
assistant that does not declare it. All channels of the assistant count, active or not; an assistant without
channels gets none. Annotation nodes are skipped.

| Node usage | Capability required |
|---|---|
| `send_message` `text_with_keyboard` with buttons or `dynamic_buttons`, `keyboard_mode` `inline` (default) | `CallbackButtons`, plus `RemoveButtons` when `remove_keyboard_after_press` is true (default) or `PersistentButtons` when false |
| same, `keyboard_mode` `reply` | `ReplyButtons`; a button with `special` `request_contact` / `request_location` needs `ShareContact` / `ShareLocation` instead |
| `input` expecting `select` or `confirm` | `CallbackButtons` |
| `input` expecting `contact` / `location` | `ShareContact` / `ShareLocation` |
| `ask_person` | `CallbackButtons` and `RemoveButtons` |
| `auth_request` method `phone` | `ShareContact` |
| `auth_request` method `sms_code` / `email_code` with a `resend_label` | `CallbackButtons` |

`auth_request@2` checks its own config at validate and publish (`NodeConfigValidatorInterface`): errors
`auth_method_unknown`, `auth_prompt_required`, `auth_button_label_required` (phone), `auth_limit_out_of_range`,
`auth_destination_required` (email), `auth_sender_missing` (no sender for the channel: SMS without a connector, email
while the platform mailer only logs); warning `auth_destination_from_flow` (the destination reads `flow.*`).

`LoopConfigChecker` emits `loop_while_condition_unchanged` (path `nodes.{loop}.config.condition`) for a `while` loop whose
condition reads a session or contact variable (or `flow.*` / `contact.*` source) that no node of the loop body writes.
The body is everything reachable from the `loop` handle up to the loop's own `loop_end`; writes are read from the save
targets of `input`, `assign` (operations and the legacy form), `send_message`, `ask_person` (`save_to_variable`), `call` (`save_to_variable`, `result_mapping`)
and `subflow` (`output_mapping`); a legacy `save_to` (`send_message`) or `save_response_to` (`call`) string counts as a write. Unlike the other warnings it is produced on every `execute()`, with or without an assistant
id, and is never an error: the value may change from outside the flow. It is skipped when the condition is on the loop's
own iterator, on a path the check cannot follow (`module.*`, `rag.*`), or when the body holds a Solution node (it may
write anything) or a `template` node (its inner writes are not expanded before publish).

`webhook_response_without_sync_trigger` (path `nodes.<id>`) is produced on every `execute()` that is given the trigger
list: a `webhook_response` node in a flow with no `webhook` or `api` trigger in `response_mode: sync` does nothing
unless the flow runs as a subflow of one that has such a trigger. It never blocks publishing.

`ButtonLimitChecker` emits `channel_button_limit_exceeded` (path `nodes.{id}`) when a keyboard is larger than a
channel declares in its `ButtonLimits`: one warning per node and per kind of limit (buttons in one message, buttons
in a row, characters in a label), naming every channel type that is exceeded together with its limit and the
actual number. A limit a channel leaves `null` is not checked. What is counted mirrors how the keyboard is built:

| Node usage | Counted |
|---|---|
| `send_message` `text_with_keyboard` with static `buttons` | total; the longest row (buttons grouped by `row`, default 0); the longest label over every translation. A label containing `{{` is skipped: its length is known only after rendering |
| same, with `dynamic_buttons` (replace the static buttons at runtime) | only `max_per_row` (default 2) against the row limit; the count is known only at runtime |
| `input` expecting `select` or `confirm` | the same as static `buttons`; labels are not templated there, so none is skipped |
| `ask_person` `buttons` | total; one button to a row, as the handler sends them; the longest label, skipping a templated one as for `send_message` |

## Publish-time checks (`PublishFlowService`)

Before `ValidateFlowService`, each `template` node is expanded into a copy of its template
(`TemplateExpander`, `adr-20261111-flow-templates-expanded-at-publish`), and the copy is then validated
with the rest of the graph. Expansion refuses `template_missing`, `template_not_found`,
`template_cross_assistant`, `template_not_published`, `template_engine_mismatch` (the template's active
definition was published with another expression engine than the flow's), `template_nested`, `template_unknown_output` (an
edge from an output the template no longer has), `template_unknown_parameter` (a non-empty
`parameter_values` entry for a parameter the template no longer has) and
`template_output_outside_template`. A template's own publish checks `template_entry_not_single`,
`template_output_invalid_name`, `template_output_has_edges`, `template_nested`,
`template_parameter_invalid_key`, `template_parameter_duplicate_key` and `template_parameter_invalid_field`
(a parameter on a field that is not a top-level schema field of an exposable type, or on a `template`,
`template_output`, `loop` or `loop_end` node), and fails with `template_breaks_flow` (path `template.hosts.<flowId>`) when a flow
that uses it would not pass these checks with the new version. The builder's validate endpoint runs the
same template checks on the draft.

After `ValidateFlowService` passes, still inside the transaction:

- `subflow_cross_assistant`: a subflow may only call a flow owned by the same assistant (looked up
  through `flow_drafts`; a missing draft is not an error here).
- `variable_type_conflict` / `variable_properties_conflict`: a typed variable already declared by a
  *different* flow in `tenant_variable_schema` cannot be redeclared with another type (or, for arrays,
  another `item_type`). Re-publishing a flow's own variables may change their types.

Then the call-graph index, the tenant variable schema and the tenant event registry are updated.

## Runtime guards that are not validation

- A session needs exactly one derived entry node; `FlowGraphResolver::resolveEntryNode()` throws
  `InvalidFlowGraphException::missingEntryNode()` otherwise.
- Reserved contact keys and group depth are enforced at write time by `ContactWriter`, not at save time.
  A leaf-versus-group clash between two nodes is reported earlier as `variable_path_conflict`; the
  `StructuralPathConflictException` stays as the guard for what validation cannot see (a stored value).
