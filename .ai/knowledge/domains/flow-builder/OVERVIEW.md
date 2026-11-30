---
id: domain-flow-builder
type: domain
status: active
summary: "Visual flow editor: drafts, autosave, validate and publish, schema-driven node config UI"
domains:
  - flow-builder
topics: []
load: domain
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
  - app/Http/Requests/SaveDraftRequest.php
  - app/Http/Requests/ValidateFlowRequest.php
  - app/Http/Requests/CallTestRequest.php
  - app/Http/Controllers/Console/FlowTemplateController.php
  - "resources/js/pages/Console/FlowTemplates/**"
  - app/Http/Controllers/Builder/BuilderPreferenceController.php
  - app/Http/Requests/UpdateBuilderPreferenceRequest.php
reviewed_at: 2026-11-23
---
# Flow builder

## Responsibility

The authoring side of flows: the Inertia + Vue visual editor, draft autosave, validation and
publishing. A draft is freely editable and is not validated; publishing validates it and creates
a new immutable flow definition inside a transaction. Runtime execution is domain `flow`.

The Telegram mini app (`resources/js/tma`) is a separate surface and not part of this domain.

## Boundaries

- Server side is Flow domain services: `SaveDraftService`, `ValidateFlowService`,
  `PublishFlowService`, `LoadBuilderFlowService`, and `Validation/`. The builder reaches runtime
  tables only through publishing.
- Node forms come from each handler's `configSchema()`, built with the support package's
  `Fapost\Support\Builder\Schema\Schema`. `NodeTypesController` walks the handler registry and
  serves them at `GET /builder/node-types`.
- The builder renders only Core components. The build-time Vite glob for Solution
  `*{Config,Preview}.vue` (ADR-06, `vendorComponents.ts`) was removed under
  `adr-20261014-solution-console-ui`: Solutions configure their action handlers in the `call` node
  through schema, and their UI goes to the console as a prebuilt bundle.

## Entry points

- Routes: `routes/builder.php` (middleware `auth`, `tenant`, `verified`); controllers in
  `app/Http/Controllers/Builder/`.
- A second page, the form schema editor (`pages/FormBuilder/FormEditor.vue`, `BuilderFormController`,
  `builder.forms.show|update`), is built from the kit and loads lazily with the kit's stylesheet; the flow builder is
  not migrated to the kit (`adr-20261130-forms-own-schema-editor`).
- Frontend: `resources/js/builder/app.ts`, the flow page `pages/FlowBuilder/FlowEditor.vue`,
  stores in `store/` (`builderStore`, `registryStore`, `selectionStore`, …), API client
  `api/builderApi.ts`, autosave `useAutoSave`.
- Two layouts of the builder tab over the same draft (`adr-20261123-flow-builder-graph-mode`): the tree
  (`FlowStructure` + `FlowSequence`, one branch level at a time) and the graph
  (`components/editor/graph/FlowGraph.vue`, loaded lazily: the whole draft on a Vue Flow canvas, branch frames, ELK
  layout from `utils/graphLayout.ts` and `utils/graphFrames.ts`, drawn by the pure `definitionGraph.ts`). The graph edits
  only through the store's operations and shares `ConfigPanel` and the delete and move dialogs with the tree. The mode is
  the staff user's (`users.builder_mode`): `builderStore.builderMode` / `setBuilderMode`, saved by
  `PUT /builder/preferences` (`BuilderPreferenceController`, `UpdateBuilderPreferenceRequest`) and read from the page's
  `flow.builderMode`; switching sits in `AppTopBar`.
- Config UI: `components/editor/ConfigPanel.vue` (the override map), `SchemaFields.vue`, and
  `components/editor/config/fieldComponents.ts` (`FIELD_COMPONENTS`, shared with the template
  parameter fields). The top-level translatable fields the Content tab and template parameters
  share are listed in `utils/translatableFields.ts`.
- Flow templates: the same editor opens a template (`kind = template`): the palette offers
  "Template output" instead of "Template", there is no trigger, and the header lists where the
  template is used and warns before a publish that republishes those flows. In a flow, the
  `template` node's handles come from the snapshot `config.outputs`, refreshed from
  `availableTemplates` on load (`utils/templateNodes.ts`). Publish expands it
  (`adr-20261111-flow-templates-expanded-at-publish`); the validate endpoint also runs the
  template checks (`TemplateExpander::draftErrors`). Template parameters
  (`adr-20261111-flow-template-parameters`): in a template, `TemplateParameterDeclarations.vue`
  under a node's config panel declares the node's exposed fields (node key `parameters`); in a
  flow, `TemplateConfig.vue` renders the snapshot `config.parameters` with the source fields'
  components into `config.parameter_values`, and the Content tab lists the translatable ones that
  are set. The console lists templates under
  `console.flow-templates.*` (`FlowTemplateController`).
- Variable vocabulary: `StorageRadio.vue` shows staff "Profile" or "Temporary", but
  `StatePathPicker.vue` and the expression placeholders still show `flow.*` / `contact.*` paths and
  namespace names.
