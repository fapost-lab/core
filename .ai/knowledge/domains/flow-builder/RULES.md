---
id: rule-flow-builder
type: rule
status: active
summary: Override lookup order, unvalidated drafts, schema-first node UI; extensions ship no builder Vue components (adr-20261014-solution-console-ui)
domains:
  - flow-builder
topics: []
load: domain
requires: []
paths:
  - "resources/js/builder/**"
  - resources/css/builder.css
  - resources/views/builder.blade.php
  - routes/builder.php
  - "app/Http/Controllers/Builder/**"
  - app/Domains/Flow/Services/SaveDraftService.php
  - app/Domains/Flow/Services/PublishFlowService.php
  - app/Domains/Flow/Services/ValidateFlowService.php
  - app/Domains/Flow/Services/LoadBuilderFlowService.php
  - "app/Domains/Flow/Validation/**"
reviewed_at: 2026-11-23
---
# Flow builder rules

Each entry names what enforces it. "Review only" means nothing fails automatically when it is
broken.

## Invariants

- **Config panel lookup order is: core override, then schema renderer** (`ConfigPanel.vue`).
- **A schema section references only fields the schema declares.** Enforced:
  `tests/Unit/Domains/Flow/NodeHandlerSchemaSectionsTest.php`.
- **Saving a draft never validates; validate and publish do.** A stale `draft_version` returns
  409. Why: autosave must not fail on a half-built graph. Enforced: `tests/Feature/Domains/Flow/BuilderApiTest.php`.
- **Every asset `builder.blade.php` loads is a declared Vite input.** Enforced:
  `tests/Unit/Frontend/ViteEntrypointsTest.php`.

## Rules

- **The builder's colours and fonts come from the kit's `tokens.css` (`@fapost/ui/tokens.css`, from the npm package),** through its own
  variables, defined only in the `:root` and `.dark` blocks of `builder.css` and of
  `node-palette.css` (the node-type colours of `nodeColors.ts`, which builder.css imports and the
  console's run graph loads too); every variable with a literal value there has a `.dark` override,
  and no builder component or script carries a literal colour. The builder's own brown is `--builder-accent`, so the token `--accent` stays
  reachable. Why: the builder follows the console's light/dark choice (the shared pre-paint script
  in `resources/views/partials/theme-script.blade.php`), and a literal stays light in the dark
  theme. Enforced: `resources/js/builder/colors.test.ts`.
  The form editor page (`pages/FormBuilder/*`) takes the kit's stylesheet instead (`ui.css`, chosen per page in
  `builder.blade.php`, never together with `builder.css`) and draws with kit tokens; its one exception is the frame of
  the contact preview, which keeps the shared renderer's own light palette (`resources/js/shared/forms`), as the contact
  sees it (`adr-20261130-forms-own-schema-editor`).

- **Every builder route authorizes through `FlowDraftPolicy`, the form editor's through `FormPolicy`:** `builder.forms.*`
  finds the form within the tenant and asks `update` on it (`ManageForms` and access to the form's assistant;
  `BuilderFormEditorTest`); its answers download (`builder.forms.answers`) asks `exportAnswers`, which adds
  `ViewContacts` (`FormAnswersExportTest`). A flow's own endpoints check
  `view`, `update` or `publish` on its draft (which includes access to the draft's assistant);
  option lists, the `call` test and the person's builder mode (`PUT /builder/preferences`) check the flow-draft permission. The credential list, and a `call` test that names a
  credential, also ask `CredentialPolicy::use` (`UseCredentials`); publishing also asks `publishChanges`, and a
  webhook secret `manageAutomations`, and resuming a paused trigger `resumeTrigger` (`update` and `ManageAutomations`). Controls the server would refuse are disabled from the shared
  `auth.permissions` (`usePermissions`), never trusted: the server stays the arbiter. The builder has no panel
  tenant to lean on. Enforced: `BuilderAuthorizationTest`, `FlowAutomationPermissionsTest`, `BuilderPreferenceTest`, `TriggerResumeEndpointTest`.

- **Whether a trigger is automatic is asked of `isAutomaticTrigger()`** (`utils/automaticTrigger.ts`), never decided
  by a literal `type !== 'message'` in a component: the server keeps the same rule in one place
  (`FlowPublishChanges::automatic()`). Review only.
- **A registered trigger type's form and a node's schema form read a `config_schema` through one helper**
  (`components/editor/config/schemaSections.ts`), so declared sections and the required list mean the same in both.
  Review only.
- **A new node's UI starts as `configSchema()` on its handler.** Add a core override only when
  the schema renderer cannot express the UI, by adding a key to the map in `ConfigPanel.vue`.
  Review only.
- **A new schema field type needs a `FIELD_COMPONENTS` entry** (`components/editor/config/fieldComponents.ts`). An unknown type silently renders
  as a text field. Review only. *(proposed)*
- **Extensions ship no builder Vue components.** A Solution's node types and its action handlers
  are configured through `configSchema()` (the node's form, the `call` node's parameters), and its
  UI goes to the console as a prebuilt bundle. Sources: `adr-20261014-solution-console-ui`,
  `adr-20261113-solution-node-types-and-state-namespace`. The build-time vendor glob of
  ADR-06 (`vendorComponents.ts`) was removed; do not bring back a per-extension hook in
  `ConfigPanel.vue` or `FlowNodeCard.vue`. Review only.
- **A button or select `value` is language-agnostic; only its label is translated.** Source:
  `conventions/multilingual.md`. Review only.
- **A palette group's key is the contract; only its label is translated.** `/builder/node-types`
  labels a Core group (a `NodeCategory` case, or `Annotation`) with `builder.palette_groups.<key>`
  in the admin UI language and a Solution's own group with its manifest `name`. A new
  `NodeCategory` case needs that line in every `lang/*/builder.php`; without it the key is shown.
  Enforced in part: `NodeTypesTenantTest`.
- **Storage-choice controls (`StorageRadio.vue`) use the Profile/Temporary vocabulary, never
  session, contact or namespace terms** — the intent of the archived builder storage spec. Review
  only. *(proposed)*
