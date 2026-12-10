---
id: convention-console-screens
type: convention
status: active
domains: []
paths:
  - "app/Http/Controllers/Console/**"
  - "app/Http/Controllers/Admin/**"
  - "app/Http/DataTable/**"
  - routes/inertia.php
  - "resources/js/pages/Console/**"
  - "resources/js/console/shell/**"
  - "resources/js/console/lib/**"
reviewed_at: 2026-12-09
summary: "How an admin or assistant console screen is built: routes, controllers, props, secrets, tables, confirmation steps"
---
# Console screens

## Practice

A console screen copies the contact-groups pilot; deviate only with a reason.

- **Routes.** The read screens the removed Filament panels served keep their URI; every name is
  `console.*` — `console.admin.<resource>.<action>` for `admin/*`, `console.<resource>.<action>` for
  `assistant/{assistant}/*`, reads `index|create|show|edit`, writes their own verbs. Laravel passes route
  parameters to the action by position, so an action under `assistant/{assistant}/…/{record}` takes
  `string $assistantKey, string $record` even when it ignores the key (the current assistant is already
  resolved; `$assistant` is left free for the model).
- **Controller orchestrates, a domain service writes.** The service finds records inside the
  current tenant (another tenant's id is a 404, a malformed one too — check `Str::isUuid` before
  Postgres sees it), creates, updates and deletes. Every action authorizes; writes go through a
  FormRequest whose `authorize()` uses the policy and whose rules repeat the database's unique
  indexes, so a duplicate is a 422, not a 500.
- **Lists use `App\Http\DataTable\DataTable`** with whitelisted sortable and searchable columns
  and a row-mapping callback; its prop shape (`rows`, `meta`, `state`, `defaults`) feeds the kit's
  `DataTable` component, which keeps search, sort, page and page size in the query string.
  Rows that come from a catalogue rather than a table (translation keys) use
  `App\Http\DataTable\ArrayDataTable`: same query string and props, filtering in memory.
- **An admin-panel screen** is a controller in `App\Http\Controllers\Admin\` on the `admin` stack; the
  shell renders it in admin mode with `NavigationBuilder::admin()`. A screen both panels share keeps
  one page and one domain service, and each controller fixes the scope it writes to (tenant or
  assistant) — the request never chooses it. Example: `Admin\TranslationController`,
  `Console\TranslationController`, `TranslationOverrideEditor`, `TranslationScope`. A record nested
  under an admin screen (an assistant's channels at `admin/assistants/{record}/channels/{channel}`)
  is found through its parent, so a mismatched pair is a 404, and reuses the console's page and
  presenter (`PresentsChannels`) with admin URLs. Example: `Admin\AssistantChannelController`.
  A screen with no Filament predecessor has no old URI to keep: it gets its own URI and `console.*`
  name, and its menu item names that route in full. Example: `Admin\SupportAccessController`.
  Figures and search results that span domains show only what the user may list: each group is
  gated by its policy's `viewAny`, and for staff who are not administrators every assistant-owned
  figure narrows to their assigned assistants. Search is a throttled JSON endpoint behind
  `navigation.searchUrl`, in both panels: the applications and the pages of their menus first
  (`ApplicationSearch`), then the records. Example: `AdminOverview`, `AdminSearch`, `ShellSearch.vue`.
- **Applications come from `ApplicationRegistry`** (the app switcher): the rail shows what it returns
  for the user, with today's panel access (the Console needs an assistant the user may open), and a
  user's pinning and order live in `users.pinned_applications`. A new application (a Solution's, once
  the extension contract feeds the registry) gets the rail, "All applications" and ⌘K from there; the
  assistant switcher shows only for an application that works per assistant. Example: `ApplicationRail`,
  `AppRail.vue`, `AllApplicationsDialog.vue`, `AppSwitcherConsoleTest`.
- **The notification bell** lives in the shell's header in both panels. The shared `notifications` prop carries
  only the unread count (one indexed count, no cache), the bell's URLs and `live` — the user's own channel
  `tenant.{tenant}.user.{user}.notifications` while a broadcaster delivers, else null; the list loads as JSON when the
  menu opens, and every bell route is throttled. The bell reads JSON, not Inertia props, so it does not call
  `useLiveUpdates` but `useBellUpdates` over the same `live-updates` parts: on the channel when the socket is
  connected (an empty announcement makes it read the count, or the list while open), otherwise polling the count
  every 60 s while the tab is visible. The server announces from one place — a `NotificationSent` listener for the
  `database` channel, plus marking read — not at each sender, and without throttling (one user's notifications are
  rare). A link the bell opens is a full page load, after the "read" write settles or a second passes. Example:
  `NotificationController`, `StaffNotificationInbox`, `StaffNotificationsAnnouncer`,
  `resources/js/console/shell/NotificationBell.vue`, `useBellUpdates.ts`.
- **A menu item may carry a second count**, `attention` (`{count, label}`, the label is what a screen reader says),
  beside its `badge`, drawn in the warning colour: the conversations item shows the threads waiting for an operator
  next to the unread ones, both counted over the inbox's own list query. Example: `NavigationBuilder`, `NavLink.vue`.
- **After a write**, toast through `Inertia::flash()` (never the session `with()`: a shared prop
  is kept in history and replays on Back). Deletes go `back()` so the list keeps its state; forms
  go to the index.
- **Pages** live in `resources/js/pages/Console/<Screen>/`, use `AppShell` as layout, read their
  strings from `page.props.translations.console.<screen>` (en, ru, uk together), and build from
  `@fapost/ui` components: `data-table`, `form-field`, `confirm-dialog`; several of a fixed list is
  `options-picker`, free-text values as chips `value-list-input`, a text per language `localized-field`
  (its errors keyed by locale through `errorsByLocale`). A control a second screen needs moves into the
  kit and takes every label through props. Permission flags for buttons come from the controller as `can`.
- **The kit is the npm package `@fapost/ui`** (`fapost-lab/ui`, checked out in `packages/fapost-ui` and linked with `npm run dev:link`): a kit change is made and
  released there, then bumped in Core. Its boundary, enforced by the package's `boundary.test.ts`: MAY
  import vue, the Inertia router, reka-ui, vue-sonner, @vueuse/core, @lucide/vue, cva/clsx/tailwind-merge;
  MUST take every label through props or `lib/messages`; MUST NOT import from Core, read page props or
  export a deep path. Why: Core and every Solution render the same kit through one import map, and a kit
  that knows Core's props cannot be released without Core.
- **The kit's own strings come from the host.** A string the kit itself shows (the DataTable's labels,
  the close button of dialogs and sheets) is a key of `KitMessages` in `@fapost/ui/lib/messages`, with
  an English default there; components read it through `useKitMessages()`. Core's `AppShell` provides
  `KIT_MESSAGES` as a getter over `translations.console` (`close`, `table`), so a language switch reaches
  the kit without a reload. A new kit string gets its key there, its default, and the key in
  `lang/{en,ru,uk}/console.php`; the kit never reads page props. Why: the kit is released apart from
  Core and rendered by Solutions too, so it cannot know Core's props or lang files.
- **The kit follows the approved mockups, not stock shadcn-vue** (the design canvas linked from the
  `ui-foundation` spec): a page adds no colours or type of its own. The one exception is the run graph's node
  cards, which take the builder's node palette (`resources/css/node-palette.css`) so a node reads the same in both. A state (active, inactive)
  is a `StatusDot`; a category or count is a soft `Badge` chosen by meaning (`info`, `neutral`,
  `success`, `warning`, `danger`); a form is a stack of `FormSection`s (title and description
  left, fields right); an empty list is `EmptyState`; a bulk delete is the `outline-danger`
  button. A new colour need becomes a token in the kit's `tokens.css` with its dark value.
- **Choices that depend on another field** (a condition's operators by its type, how many values each
  takes) reach the client as a prop built from one domain source (an enum's methods); the client holds
  no literal of them, and the FormRequest validates the same pair from the same source. Example:
  `ContactSegmentController::schema()`, `ContactSegmentRequest`, `resources/js/pages/Console/ContactSegments/rules.ts`.
- **Dictionaries with keys from data** (contact attributes, platform meta) go into props as lists of
  `{key, value}`: a JSON object reorders numeric keys in JS, and `jsonb` reorders all of them.
  When such a form shows stored values as text, a row whose key and shown value come back unchanged
  keeps the stored value and its type; only an edited or new row is saved as a string, so saving
  another tab never rewrites `3` as `"3"`. Example: `AssistantSettingsService::settingsMap()`.
- A bulk delete as one query skips model events; say so on the method, and delete model by model
  where observers matter. A delete with a guard (a content group that still holds flows, templates or forms, a
  flow with live sessions) is always per record: the service throws a domain exception, the controller turns it
  into `Inertia::flash('error')`, and a bulk delete skips the blocked records and reports both
  counts.
- **The console has no implicit tenancy scope.** Every service query filters `tenant_id` and, for
  assistant-owned records, `assistant_id` itself. A policy that checks the record's assistant
  (`FlowDraftPolicy`) gets its `can` flags from an unsaved model with the current assistant set
  as its relation (`FlowDraftService::abilityProbe()`); a bare `new Model()` has no assistant and
  answers false.
- **Filters and grouping** go through `DataTable`'s optional `filters` (`filter[key]`) and `groups`
  (`group=key`) — whitelisted closures; their keys appear in the props only on a table that
  declares them. The kit's `data-table` draws group headers from a `groupOf` callback.
- **Secrets never reach the browser.** A token or key is in no prop, row or flash message (two deliberate exceptions:
  the new webhook hash is flashed once after a rotation, to the one who may rotate; a tenant API token's
  plain value is flashed once after it is issued or rotated, `Admin\ApiTokenController`, `apiToken`): the edit form
  shows it empty and an empty value means "keep what is stored". When an external provider refuses after the
  record is saved, the write still succeeds; the toast is a fixed, translated error chosen from the stored outcome
  (the channel's status, or the request's sync outcome), never from an exception, whose message can carry the
  request URL and with it the secret. A secret form field also goes into the exception handler's `dontFlash`
  (`bootstrap/app.php`): a refused form flashes its input to the session, and a FormRequest property is not
  read for that. Examples: `ChannelController`, `CredentialController` (`secrets`).
- **A step that reaches people carries what the person confirmed and is conditional on the status.**
  The confirmation dialog holds the row's `revision`; the service locks the record, compares it, and
  the write itself carries the status in its `WHERE`, so a double click, a second tab or a replayed POST
  does the step once. A list that shows live progress polls (`usePoll`, partial reload of `table` only)
  only while a row is running, and gives up after a fixed time. Example: `BroadcastController`,
  `BroadcastService`, `SendDialog.vue`.
  A free-form message to a person (an operator's reply) carries a `request_id` the client keeps for
  one draft: the service reserves it as `pending` with a short TTL, marks it `sent` only after a
  confirmed send, and passes it on as the outbound idempotency key. A definite refusal releases the
  reservation; an ambiguous failure, or a duplicate answer from the outbound path, is "not confirmed":
  the draft stays and nothing is resent until the reservation expires. Example: `ConversationInbox`.
- **A screen that follows live activity** takes a `live` prop (`{channel, event}`) from its controller
  and calls `useLiveUpdates`: Echo when a broadcaster delivers and a client is registered, polling
  otherwise. The server announces only after the commit, only while a screen marks itself watched
  (`FlowActivityWatchers`), throttled per assistant, and a failed announcement is reported, never
  thrown into the flow step. The event carries no data: the page reloads its own props. Example:
  `FlowSessionController`, `FlowActivityNotifier`, `resources/js/console/lib/useLiveUpdates.ts`.
  The browser learns how to reach the socket at runtime from the shared `broadcaster.client` prop
  (never a secret, `null` for guests), not from `VITE_*` build variables: self-hosters run prebuilt
  images. The Echo client is a lazy chunk and counts as registered only while its connection is
  `connected`; a lost socket or a refused channel puts the screen back on polling.
- **Every `flow_logs` query has a time window** (the list a period, at most 30 days; a record ±5
  minutes around the time in its ULID), so it touches the partitions it needs. Example:
  `FlowLogInspector`.
- **A report read on demand** (node usage, `Admin\NodeUsageController`, `Console/AdminNodeUsage`) shares its query
  service with the command that prints the same report (`flow:node-usage`), takes the dashboard's period
  (`FlowActivityPeriod`, here 30 days by default — the `flow_logs` retention) and is not polled. Run figures from
  `flow_logs` are given only with `viewAny` of `FlowLog`; without it the period is ignored and rows only the log knows of
  are left out, so the hidden columns leak nothing. A claim that holds only over the whole tenant ("no flow uses this
  type") is given to administrators only and over the whole retention, whatever period is shown. No rollup table:
  measured on PostgreSQL, 3M log rows of 30 days with 500k sessions read in about 1.7 s.
- **A read of `analytics_events` is bounded the same way** (a `FlowActivityPeriod`, bounds with their offset through
  `TimestampWindow`) and finds a flow through the event's session (`payload.session_id`, cast to `uuid` only when
  well-formed, so the join uses the key; a text comparison measured ten times slower). Sessions are deleted
  (automation-run retention, a contact's deletion), so events whose session is gone are counted apart for
  administrators, never dropped, and not at all for staff narrowed to some assistants. No rollup table: 13k events of
  30 days against 500k sessions read in about 0.1 s on PostgreSQL. Example: `FlowRunAnalytics`, `FlowRunsCard.vue`.
- **The builder is a separate Inertia app**: reach it with a plain `<a>` or `Inertia::location()`
  to the named route `builder.flows.show`, never a `<Link>` or a redirect. A related record
  created from inside a form (a new content group from a flow's form) uses its own `*-inline` route that redirects
  back with the new id in the flash.

- **A screen that changes a tenant-level switch** (`Admin\SolutionController`, `SolutionsPresenter`, `Console/AdminSolutions`)
  authorizes with the permission of the settings it edits, writes only through the domain's single writer with the
  staff user as the actor (so the journal names them), redirects `303` to the index with a flashed toast, and asks
  for confirmation only where the switch stops running work (turning off, not on). Whether the tenant may do it is
  asked in one presenter method that the controller repeats before writing.

- **A screen about the installation's own services** (`Admin\HealthController`, `HealthPresenter`, `Console/AdminHealth`) opens
  behind `ViewSystem`, and its menu item repeats that condition. In `single` mode it shows the whole installation; in
  `host` mode the controller passes `scope: tenant` and the report through `TenantHealthSlice` and
  `HealthPresenter::tenantPage()`: the tenant's own channels and ingress drift only, no reasons, addresses, connections,
  specifications or queue card (the tenant comes from the explicit tenant context). The report is an
  `Inertia::optional` prop the page fetches itself and polls with a partial reload, never over Reverb (a page about the
  websocket must not need it). Nothing defaults to green: loading, a failed request, a service the report did not mention
  and data older than two intervals each have their own state, and a request that hangs is cancelled after 10 s. What the
  probes say is scrubbed before it leaves (URLs lose credentials and query; channel names are not sent).

## Example

`ContactGroupController`, `ContactGroupService`, `ContactGroupRequest`,
`DestroyContactGroupsRequest`, `resources/js/pages/Console/ContactGroups/*`,
`tests/Feature/Console/ContactGroupsConsoleTest.php`. With filters, grouping, guards and an
assistant-owned policy: `FlowController`, `FlowDraftService`, `resources/js/pages/Console/Flows/*`.
With a confirmed irreversible step, a live reach count and a localized field: `BroadcastController`,
`BroadcastService`, `resources/js/pages/Console/Broadcasts/*`. A form with a tree of rules whose choices come from the domain: `ContactSegmentController`,
`ContactSegmentService`, `ContactSegmentRequest`, `resources/js/pages/Console/ContactSegments/*`. A card with narrow writes (replace a set, no create or delete): `ContactController`,
`AssistantContactService`, `ContactCard`, `resources/js/pages/Console/Contacts/*`.

## Rationale

About thirty screens are built the same way. One worked pattern, reviewed once, keeps tenant isolation,
authorization and list behaviour identical across them, and makes a screen that differs stand out
in review.
