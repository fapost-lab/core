# 10. Registered Nodes Catalog

Reflects the handlers actually registered in `FlowServiceProvider::registerCoreNodeHandlers()`
(called from the `NodeHandlerRegistry` singleton factory in `register()`). All 24 are Core
handlers, at `v1` except `auth_request@2` and `form@2` (`auth_request@1` and `form@1` stay registered
beside them).

| Type | Version | Category | Class | Purpose | Spec |
|---|---:|---|---|---|---|
| `send_message` | 1 | `Core` | `SendMessageNodeHandler` | Sends text/media content with an optional inline or reply keyboard; can wait for a button press or a configured timeout. | [01-send-message.md](../../../reference/specs/flow-engine/nodes/01-send-message.md) |
| `input` | 1 | `Core` | `InputNodeHandler` | Prompts the contact, parks until a matching reply arrives, validates it and stores it — or ingests media attachments. | [02-input.md](../../../reference/specs/flow-engine/nodes/02-input.md) |
| `branch` | 1 | `Logic` | `BranchNodeHandler` | Evaluates ordered rules against a resolved operand and routes through the first match's handle, else `default`. | [03-branch.md](../../../reference/specs/flow-engine/nodes/03-branch.md) |
| `delay` | 1 | `Logic` | `DelayNodeHandler` | Pauses the session for a configured number of seconds via a scheduled resume job. | [04-delay.md](../../../reference/specs/flow-engine/nodes/04-delay.md) |
| `assign` | 1 | `Data` | `AssignNodeHandler` | Writes one or more computed values into flow/contact state. | [05-assign.md](../../../reference/specs/flow-engine/nodes/05-assign.md) |
| `call` | 1 | `Integration` | `CallNodeHandler` | Invokes an external HTTP endpoint or an in-process action handler through a pluggable transport; routes on `success`/`error`. | [06-call.md](../../../reference/specs/flow-engine/nodes/06-call.md) |
| `emit_event` | 1 | `Logic` | `EmitEventNodeHandler` | Publishes a tenant-scoped event, fire-and-forget, so subscribed event-triggers can start other flows. | [07-emit-event.md](../../../reference/specs/flow-engine/nodes/07-emit-event.md) |
| `subflow` | 1 | `Logic` | `SubflowNodeHandler` | Pauses the parent session and starts a child flow session, resuming the parent when the child ends. | [08-subflow.md](../../../reference/specs/flow-engine/nodes/08-subflow.md) |
| `start_flow` | 1 | `Logic` | `StartFlowNodeHandler` | Queues a start of another flow as a conversation of a contact named by an expression, on the target flow's bot, once per step; leaves by `started`, `busy`, `no_channel` or `error`. | [start-flow.md](../../../reference/specs/flow-engine/nodes/start-flow.md) |
| `template` | 1 | `Logic` | `App\Domains\Flow\Handlers\TemplateNodeHandler` | Pass-through reference node for a flow template; returns handle `enter`. Expanded into the template's published graph at flow publish. | No standalone node spec; see `.ai/knowledge/adr/20261111-flow-templates-expanded-at-publish.md` |
| `template_output` | 1 | `Logic` | `TemplateOutputNodeHandler` | Pass-through named exit of a template (template-only); returns `default`. | No standalone node spec; see `.ai/knowledge/adr/20261111-flow-templates-expanded-at-publish.md` |
| `rag_query` | 1 | `AI` | `RagQueryNodeHandler` | Queries a RAG provider via `RagAdapterRegistry` and writes the structured result into `state.rag.*`. | No standalone node spec; moves to the AI Solution, see `.ai/specs/ai-solution/` |
| `webhook_response` | 1 | `Logic` | `WebhookResponseNodeHandler` | Hands the waiting caller of the webhook or API trigger that started the run (trigger in `response_mode: sync`) a status 200–499 and a JSON or text body rendered from state, keyed by the run root's `(trigger_id, fire_key)`; first answer wins; a no-op outside a wait; always continues through `default`. Needs no contact. | No standalone node spec; see `.ai/knowledge/adr/20261119-flow-webhook-trigger.md` |
| `end` | 1 | `Logic` | `EndNodeHandler` | Terminal node — marks the session ended with a discriminated status (`success`/`cancelled`/`failed`). | [10-end.md](../../../reference/specs/flow-engine/nodes/10-end.md) |
| `loop` | 1 | `Logic` | `LoopNodeHandler` | Evaluates a loop continuation condition (counted or while) and routes into the loop body (`loop`) or past it (`default`). | [11-loop.md](../../../reference/specs/flow-engine/nodes/11-loop.md) |
| `loop_end` | 1 | `Logic` | `LoopEndNodeHandler` | Increments the loop iterator and signals the engine to navigate back to the parent `loop` node (engine special-case, no edge). | [11-loop.md](../../../reference/specs/flow-engine/nodes/11-loop.md) |
| `set_tag` | 1 | `Data` | `SetTagNodeHandler` | Adds, removes or toggles a tag on the current contact. | [set-tag.md](../../../reference/specs/flow-engine/nodes/set-tag.md) |
| `notify` | 1 | `Contact` | `NotifyNodeHandler` | Sends a queued notification to staff (admin-panel escalation); its retired contacts mode, kept only as published, starts a broadcast of the node's assistant through Broadcasting. | [notify.md](../../../reference/specs/flow-engine/nodes/notify.md) |
| `auth_request` | 1 | `Contact` | `AuthRequestNodeHandler` | Evaluates the `basic` challenge (operator comparison) and, on a pass, raises the `contact.is_authenticated` flag. Always continues through `default`. Kept for nodes published as version 1. | [auth-request.md](../../../reference/specs/flow-engine/nodes/auth-request.md) |
| `auth_request` | 2 | `Contact` | `AuthRequestV2NodeHandler` | `basic`, `phone` (the contact's own shared number), `sms_code`, `email_code` (a one-time code through the channel's `OneTimeCodeSenderInterface`). Raises the flag and exits `authenticated`, else `failed` with a reason. | [auth-request.md](../../../reference/specs/flow-engine/nodes/auth-request.md) |
| `request_operator` | 1 | `Conversation` | `RequestOperatorNodeHandler` | Places an operator request on the conversation thread (bot to `queued`), notifies the operators and the contact, and waits; leaves by `returned`, `cancelled` or `timeout`. | [request-operator.md](../../../reference/specs/flow-engine/nodes/request-operator.md) |
| `ask_person` | 1 | `Conversation` | `AskPersonNodeHandler` | Asks a contact (the addressee, by expression) a question with buttons through the run's assistant and parks until an answer or the timeout; leaves by the pressed button's handle, `timeout` or `error`. Context-free: works in contactless runs. | [ask-person.md](../../../reference/specs/flow-engine/nodes/ask-person.md) |
| `form` | 1 | `Conversation` | `FormNodeHandler` | Sends the run's contact a form (a web-app button where the channel opens one over `https`, else the hosted-page link) with a signed link token and waits; leaves by `submitted` (answers saved to the `save_to` json variable), `timeout` or `error`. Needs a contact. Stores and validates `contact_mapping` but never applies it. Kept for nodes published as version 1. | — |
| `form` | 2 | `Conversation` | `FormV2NodeHandler` | `form@1` plus the profile field mapping: on `submitted` each answer named in `contact_mapping` is written to the contact through `ContactWriter`. Blank, empty and object-shaped answers are skipped; `contact.is_authenticated` and `contact.language` are refused; an unwritable target is logged without the answer and skipped; a list is appended element by element to an array variable. Same exits as `form@1`. Needs a contact. | — |

`category()` values above come from each handler's own override; `SendMessageNodeHandler` and
`InputNodeHandler` don't override it and fall back to `AbstractVersionedHandler::category()`,
which returns `'Core'`.

## How registration works

`FlowServiceProvider::register()` binds `NodeHandlerRegistry` as a singleton whose factory calls
`registerCoreNodeHandlers()`, which lists the 24 handler classes above and calls
`$registry->register($handlerClass)` for each. Per
[ADR-0001](../../../../.ai/knowledge/adr/0001-node-handlers-built-per-scope.md), the registry
keeps only the handler **class** (a throwaway instance is built once at registration to read and
validate `type()`/`version()`); `resolve()` and `all()` then build a fresh instance on every call
through `NodeHandlerFactoryInterface` (`ContainerNodeHandlerFactory`), which always resolves
through the container's current scope. This is what lets handler constructors take ordinary
scoped dependencies (tenant context, translators, senders) without leaking them across Horizon
jobs for different tenants. `FlowServiceProvider::boot()` freezes the registry outside the
`testing` environment so Plugins can no longer add handlers after boot. A Solution adds action handlers
(`call` node, `handler` transport), never node handlers.

## Keeping this catalog current

If you add a new node:

1. Register its handler class in `FlowServiceProvider::registerCoreNodeHandlers()`.
2. Add a row here and a spec file under `docs/reference/specs/flow-engine/nodes/`.
