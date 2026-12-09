import {defineStore} from 'pinia'
import {newUlidAsUuid} from '@builder/utils/ulid'
import {computed, nextTick, ref, watch} from 'vue'
import {nanoid} from 'nanoid'
import {buildTree} from '@builder/utils/buildTree'
import {nodeMustBeLast} from '@builder/utils/nodeTerminal'
import {
    edgesToDropAfterReselect,
    refreshTemplateSnapshots,
    templateSelectionPatch,
} from '@builder/utils/templateNodes'
import {useSelectionStore} from '@builder/store/selectionStore'
import {useRegistryStore} from '@builder/store/registryStore'
import {saveBuilderMode} from '@builder/api/builderApi'
import type {
  ActiveTab,
  AvailableForm,
  AvailableTemplate,
  BuilderMode,
  TemplateParameterDeclaration,
  FlowKind,
  BuilderFlowPayload,
  BuilderTrigger,
  WebhookEndpointInfo,
  TriggerStateInfo,
  ApiTriggerInfo,
  FlowDefinition,
  FlowEdge,
  FlowNode,
  NodeConfig,
  ReadOnlyNotice,
  SaveStatus,
  TriggerType,
  ValidationResult,
} from '@builder/dto/types'

function normalizeDefinition(raw: unknown): FlowDefinition {
    if (raw == null) {
        return { nodes: [], edges: [] }
    }

    if (Array.isArray(raw)) {
        return { nodes: raw as FlowNode[], edges: [] }
    }

    if (typeof raw === 'object') {
        const obj = raw as { nodes?: unknown; edges?: unknown }
        return {
            nodes: Array.isArray(obj.nodes) ? (obj.nodes as FlowNode[]) : [],
            edges: Array.isArray(obj.edges) ? (obj.edges as FlowEdge[]) : [],
        }
    }

    return { nodes: [], edges: [] }
}

function normalizeTriggers(raw: unknown): BuilderTrigger[] {
    if (!Array.isArray(raw)) {
        return []
    }

    const triggers: BuilderTrigger[] = []

    for (const item of raw) {
        if (!item || typeof item !== 'object') {
            continue
        }

        const trigger = item as { id?: unknown; type?: unknown; is_active?: unknown; priority?: unknown; config?: unknown }

        if (typeof trigger.id !== 'string' || trigger.id === '' || typeof trigger.type !== 'string') {
            continue
        }

        triggers.push({
            id: trigger.id,
            type: trigger.type as TriggerType,
            is_active: typeof trigger.is_active === 'boolean' ? trigger.is_active : true,
            priority: Number.isInteger(trigger.priority) ? (trigger.priority as number) : 100,
            config: typeof trigger.config === 'object' && trigger.config !== null
                ? (trigger.config as Record<string, unknown>)
                : {},
        })
    }

    return triggers
}

function defaultTriggerConfig(type: TriggerType): Record<string, unknown> {
    return type === 'message' ? { keywords: [], phrases: [] } : {}
}

/**
 * Node types whose answer buttons are exits of their own (handle = button id), with the exits that are not buttons:
 * an edit that drops a button prunes its edge, never one of these. A handle-less edge counts as `default`.
 */
const BUTTON_NODE_FIXED_HANDLES: Record<string, string[]> = {
    send_message: ['default'],
    ask_person:   ['default', 'timeout', 'error'],
}

export const useBuilderStore = defineStore('builder', () => {
    const flowId = ref<string | null>(null)
    const flowName = ref('')
    const draftVersion = ref<number | null>(null)
    const publishedVersion = ref<number | null>(null)
    const definition = ref<FlowDefinition>({ nodes: [], edges: [] })
    const triggers = ref<BuilderTrigger[]>([])
  /**
   * Tenant-wide event registry as loaded from the server when the flow
   * opened. `availableEvents` (below) merges this with locally declared
   * `emit_event` nodes so the trigger picker can use brand-new event
   * names before the first publish round-trips them through the
   * tenant registry.
   */
  const tenantEvents = ref<string[]>([])
    /** Webhook endpoints that exist for this flow's triggers, keyed by lower-cased trigger id. */
    const webhookEndpoints = ref<Record<string, WebhookEndpointInfo>>({})
    /** Admission state of the flow's live triggers that have one, keyed by lower-cased trigger id. */
    const triggerStates = ref<Record<string, TriggerStateInfo>>({})
    /** Where the flow's API triggers are called and their tokens issued. */
    const apiTrigger = ref<ApiTriggerInfo | null>(null)
    const contentBaseLanguage = ref('en')
    const availableLanguages = ref<string[]>([])
    const availableFlows     = ref<Array<{id: string; name: string}>>([])
    // 'template' flows have no trigger and no auto-appended End, and use template_output nodes.
    const kind               = ref<FlowKind>('flow')
    const availableTemplates = ref<AvailableTemplate[]>([])
    const availableForms = ref<AvailableForm[]>([])
    const usedBy             = ref<Array<{id: string; name: string}>>([])
    const isTemplate         = computed(() => kind.value === 'template')
    const availableActions   = ref<string[]>([])
    const availableCountries = ref<Array<{value: string; label: string}>>([])

    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const tree = computed(() => buildTree(definition.value.nodes ?? [], definition.value.edges ?? []) as any)

  /**
   * Union of tenant-published events (from server registry) and event
   * names declared on `emit_event` nodes that currently live in this
   * flow's draft. Lets the trigger picker reference a freshly created
   * event before it's been through a publish cycle.
   */
  const availableEvents = computed<string[]>(() => {
    const fromNodes = definition.value.nodes
      .filter((node) => node.type === 'emit_event')
      .map((node) => {
        const cfg = (node.config ?? {}) as Record<string, unknown>
        const name = cfg.event_type ?? cfg.event_name
        return typeof name === 'string' ? name.trim() : ''
      })
      .filter((name) => name !== '')
    return Array.from(new Set([...tenantEvents.value, ...fromNodes])).sort()
  })
    /**
     * View-only mode: the tenant is stopped and the user is not platform support. Set from the
     * server on load, or flipped by a 423 `tenant_stopped` answer when the mode changed while the tab
     * was open. Every mutator below is a no-op in it; the server refuses the writes as well.
     */
    const readOnly = ref(false)
    /** The operator's notice carried by a 423 answer; null until one arrives (the shared page prop covers load). */
    const readOnlyNotice = ref<ReadOnlyNotice | null>(null)
    const saveStatus = ref<SaveStatus>('idle')
    // True from the moment the user mutates definition or trigger after the
    // last successful save. Flips back to false on `setSaveStatus('saved')`
    // and on `init()` (fresh hydrate). Watch is enabled only post-hydration
    // so the initial assignment in init() doesn't mark the flow dirty.
    const isDirty   = ref(false)
    let hydrated    = false
    const activeTab = ref<ActiveTab>('builder')
    /**
     * The layout the author works in: the tree (structure + sequence) or the graph. A choice of the person, not of the
     * draft — it is kept on the staff user (`users.builder_mode`), never in the definition, the undo stack or the
     * dirty flag, and switching works in a read-only draft too.
     */
    const builderMode = ref<BuilderMode>('tree')
    const validationResult = ref<ValidationResult | null>(null)
    const validationOpen = ref(false)
    const undoStack = ref<string[]>([])
    const redoStack = ref<string[]>([])
    const MAX_UNDO = 50

    const nodesWithErrors = computed<Set<string>>(() => {
        const errors = validationResult.value?.errors
        if (!Array.isArray(errors) || errors.length === 0) {
            return new Set()
        }

        return new Set(
            errors
                .map((error) => error?.path?.split('.')?.[1])
                .filter(Boolean) as string[],
        )
    })

    /**
     * Self-heal loop constructs: every loop node must have a paired loop_end
     * terminating its `loop` branch. Drafts authored before the auto-managed
     * loop_end existed (or mangled externally) get the missing node recreated
     * here. Returns true when anything was repaired.
     */
    function healLoopConstructs(def: FlowDefinition): boolean {
        let healed = false

        for (const loop of def.nodes.filter((n) => n.type === 'loop')) {
            const hasLoopEnd = def.nodes.some(
                (n) => n.type === 'loop_end' && (n.config?.loop_node_id as string | undefined) === loop.id,
            )
            if (hasLoopEnd) continue

            const loopEndId = nanoid(10)
            def.nodes.push({
                id:      loopEndId,
                type:    'loop_end',
                version: 1,
                config:  { loop_node_id: loop.id },
            })

            // Attach at the end of the existing body chain (follow default
            // edges from the `loop` handle); empty body → wire loop directly.
            let tailId = loop.id
            let tailHandle = 'loop'
            let next = def.edges.find((e) => e.from === tailId && (e.handle ?? 'default') === tailHandle)
            while (next) {
                tailId = next.to
                tailHandle = 'default'
                next = def.edges.find((e) => e.from === tailId && (e.handle ?? 'default') === 'default')
            }
            def.edges.push({ id: nanoid(10), from: tailId, to: loopEndId, handle: tailHandle })

            healed = true
        }

        return healed
    }

    /**
     * Self-heal the terminal `end`: every flow is created with one
     * (CreateFlowAction seeds it), but nothing stops an author from deleting it,
     * and then the chain just trails off with no visible finish. Re-append it
     * when the main chain has no terminator of its own. Returns true when the
     * definition changed.
     *
     * Deliberately conservative — skipped when the chain already ends in a node
     * that owns its exits (branch, inline keyboard, call, subflow, loop_end):
     * appending after those would produce an unreachable node, not a terminal.
     */
    function healTerminalEnd(def: FlowDefinition): boolean {
        // A template closes its paths with template_output nodes, never a flow End.
        if (isTemplate.value) return false

        if (def.nodes.some((n) => n.type === 'end')) return false

        const endNode: FlowNode = {
            id:      nanoid(10),
            type:    'end',
            version: 1,
            config:  { status: 'success' },
        }

        if (def.nodes.length === 0) {
            def.nodes.push(endNode)
            return true
        }

        // Root of the main chain: the node no edge points at.
        const targeted = new Set(def.edges.map((e) => e.to))
        const root     = def.nodes.find((n) => !targeted.has(n.id))
        if (!root) return false

        let tail = root
        let next = def.edges.find((e) => e.from === tail.id && (e.handle ?? 'default') === 'default')
        while (next) {
            const node = def.nodes.find((n) => n.id === next!.to)
            if (!node) break
            tail = node
            next = def.edges.find((e) => e.from === tail.id && (e.handle ?? 'default') === 'default')
        }

        if (nodeMustBeLast(tail)) return false

        def.nodes.push(endNode)
        def.edges.push({ id: nanoid(10), from: tail.id, to: endNode.id, handle: 'default' })

        return true
    }

    /**
     * Ensure the chain hanging off a branch slot finishes with an End.
     *
     * Opening a button / rule branch should show where that path stops, the
     * same way the main flow does. Skipped when the branch already terminates
     * (an End, or a node that owns its own exits) — this only fills a gap, it
     * never appends after real work. Returns true when a node was added.
     */
    function ensureBranchEnd(parentId: string, handle: string): boolean {
        if (isTemplate.value) return false

        const def = definition.value

        const parent = def.nodes.find((n) => n.id === parentId)
        if (!parent) return false

        const endNode: FlowNode = {
            id:      nanoid(10),
            type:    'end',
            version: 1,
            config:  { status: 'success' },
        }

        const entry = def.edges.find((e) => e.from === parentId && (e.handle ?? 'default') === handle)

        if (!entry) {
            def.nodes.push(endNode)
            def.edges.push({ id: nanoid(10), from: parentId, to: endNode.id, handle })

            return true
        }

        let tail = def.nodes.find((n) => n.id === entry.to) ?? null
        if (!tail) return false

        let next = def.edges.find((e) => e.from === tail!.id && (e.handle ?? 'default') === 'default')
        while (next) {
            const node = def.nodes.find((n) => n.id === next!.to)
            if (!node) break
            tail = node
            next = def.edges.find((e) => e.from === tail!.id && (e.handle ?? 'default') === 'default')
        }

        if (tail.type === 'end' || nodeMustBeLast(tail)) return false

        def.nodes.push(endNode)
        def.edges.push({ id: nanoid(10), from: tail.id, to: endNode.id, handle: 'default' })

        return true
    }

    function init(flow: BuilderFlowPayload) {
        hydrated = false
        flowId.value = flow.flowId
        flowName.value = flow.name
        draftVersion.value = flow.draftVersion
        publishedVersion.value = flow.publishedVersion ?? null
        readOnly.value = flow.readOnly === true
        readOnlyNotice.value = null
        builderMode.value = flow.builderMode === 'graph' ? 'graph' : 'tree'
        kind.value = flow.kind === 'template' ? 'template' : 'flow'
        availableTemplates.value = Array.isArray(flow.availableTemplates) ? flow.availableTemplates : []
        availableForms.value = Array.isArray(flow.availableForms) ? flow.availableForms : []
        usedBy.value = Array.isArray(flow.usedBy) ? flow.usedBy : []
        definition.value = normalizeDefinition(flow.definition)
        // Template nodes follow their published template; flags dirty only on a real change.
        const refreshedTemplates = refreshTemplateSnapshots(definition.value.nodes, availableTemplates.value)
        const healedLoops = healLoopConstructs(definition.value)
        const healedEnd   = healTerminalEnd(definition.value)
        triggers.value = normalizeTriggers(flow.triggers)
      tenantEvents.value = Array.isArray(flow.availableEvents) ? flow.availableEvents : []
        webhookEndpoints.value = flow.webhookEndpoints && !Array.isArray(flow.webhookEndpoints) ? { ...flow.webhookEndpoints } : {}
        triggerStates.value = flow.triggerStates && !Array.isArray(flow.triggerStates) ? { ...flow.triggerStates } : {}
        apiTrigger.value = flow.apiTrigger ?? null
        contentBaseLanguage.value = flow.contentBaseLanguage ?? 'en'
        availableLanguages.value = Array.isArray(flow.availableLanguages) ? flow.availableLanguages : []
        availableFlows.value     = Array.isArray(flow.availableFlows) ? flow.availableFlows : []
        availableActions.value   = Array.isArray(flow.availableActions) ? flow.availableActions : []
        availableCountries.value = Array.isArray(flow.availableCountries) ? flow.availableCountries : []
        // A healed definition differs from the persisted draft — flag dirty so
        // the repaired loop_end / end nodes reach the backend on the next save.
        isDirty.value = !readOnly.value && (healedLoops || healedEnd || refreshedTemplates)
        // The dirty watcher is queued by the assignments above and runs after this
        // function returns; re-arm it only once that flush is done, so loading a
        // flow does not by itself mark the draft as edited.
        void nextTick(() => {
            hydrated = true
        })
    }

    function enterReadOnly(notice: ReadOnlyNotice | null = null) {
        readOnly.value = true
        readOnlyNotice.value = notice
        isDirty.value = false
        saveStatus.value = 'idle'
    }

    function setDraftVersion(v: number | null) {
        draftVersion.value = v
    }

    function setPublishedVersion(version: number | null) {
        publishedVersion.value = version
    }

    /** Appends a new trigger with a fresh id and returns that id ('' in read-only mode). */
    function addTrigger(type: TriggerType = 'message'): string {
        if (readOnly.value) return ''
        // The id becomes the trigger's flow_triggers primary key on publish, so it is a ULID (ADR-03).
        const id = newUlidAsUuid()
        triggers.value = [
            ...triggers.value,
            { id, type, is_active: true, priority: 100, config: defaultTriggerConfig(type) },
        ]

        return id
    }

    function updateTrigger(id: string, patch: Record<string, unknown>) {
        if (readOnly.value) return
        const index = triggers.value.findIndex((item) => item.id === id)
        if (index === -1) return
        const current = triggers.value[index]
        // Switching the type starts from the patch's own config; otherwise the config is merged.
        const typeChanged = typeof patch.type === 'string' && patch.type !== current.type
        const next = {
            ...current,
            ...patch,
            id: current.id,
            config: {
                ...(typeChanged ? {} : current.config),
                ...((patch.config as Record<string, unknown>) ?? {}),
            },
        } as BuilderTrigger
        triggers.value = triggers.value.map((item, i) => (i === index ? next : item))
    }

    function deleteTrigger(id: string) {
        if (readOnly.value) return
        triggers.value = triggers.value.filter((item) => item.id !== id)
    }

    function setTriggerStates(states: Record<string, TriggerStateInfo>) {
        triggerStates.value = states && !Array.isArray(states) ? { ...states } : {}
    }

    function setWebhookEndpoint(triggerId: string, info: WebhookEndpointInfo) {
        webhookEndpoints.value = { ...webhookEndpoints.value, [triggerId.toLowerCase()]: info }
    }

    // The autosave composable registers how to push the draft now; callers that act on the saved draft await it.
    let draftFlusher: (() => Promise<boolean>) | null = null

    function registerDraftFlusher(flusher: () => Promise<boolean>) {
        draftFlusher = flusher
    }

    async function flushDraft(): Promise<boolean> {
        return draftFlusher === null ? true : draftFlusher()
    }

    function setSaveStatus(status: SaveStatus) {
        saveStatus.value = status
        if (status === 'saved') {
            isDirty.value = false
        }
    }

    function setActiveTab(tab: ActiveTab) {
        activeTab.value = tab
    }

    /**
     * Switches the layout at once and stores the choice for the person in the background. A refused or failed save
     * (a stopped tenant answers 423) keeps the switch for this page: the layout is a view, nothing of the draft rides
     * on it, so there is nothing to roll back.
     */
    function setBuilderMode(mode: BuilderMode): Promise<void> {
        if (builderMode.value === mode) {
            return Promise.resolve()
        }

        builderMode.value = mode

        return saveBuilderMode(mode).then(() => undefined, () => undefined)
    }

    function setValidationResult(result: ValidationResult | null, open = true) {
        validationResult.value = result
        if (open) {
            validationOpen.value = true
        }
    }

    function closeValidation() {
        validationOpen.value = false
    }

    function snapshot() {
        undoStack.value.push(JSON.stringify(definition.value))
        if (undoStack.value.length > MAX_UNDO) {
            undoStack.value.shift()
        }
        redoStack.value = []
    }

    function undo() {
        if (readOnly.value) return
        if (!undoStack.value.length) {
            return
        }

        redoStack.value.push(JSON.stringify(definition.value))
        definition.value = JSON.parse(undoStack.value.pop()!) as FlowDefinition
    }

    function redo() {
        if (readOnly.value) return
        if (!redoStack.value.length) {
            return
        }

        undoStack.value.push(JSON.stringify(definition.value))
        definition.value = JSON.parse(redoStack.value.pop()!) as FlowDefinition
    }

    function insertNode(afterNodeId: string, handle = 'default', type: string, version: number): string | null {
        if (readOnly.value) return null
        const newNodeId = nanoid(10)

        if (!afterNodeId) {
            const incomingNodeIds = new Set(definition.value.edges.map((edge) => edge.to))
            const roots = definition.value.nodes.filter((node) => !incomingNodeIds.has(node.id))

            // Allow inserting into an empty flow (0 roots) or before the single root (1 root).
            if (roots.length > 1) {
                return null
            }
        }

        snapshot()

        const edgeIndex = definition.value.edges.findIndex(
            (edge) => edge.from === afterNodeId && (edge.handle ?? 'default') === handle,
        )

        const registryStore = useRegistryStore()
        const defaultConfig: NodeConfig = registryStore.getByType(type, version)?.config_schema?.default_config ?? {}

        const newNode: FlowNode = {
            id: newNodeId,
            type,
            version,
            config: { ...defaultConfig },
        }

        definition.value.nodes.push(newNode)

        if (!afterNodeId) {
            const incomingNodeIds = new Set(definition.value.edges.map((edge) => edge.to))
            const roots = definition.value.nodes.filter((node) => node.id !== newNodeId && !incomingNodeIds.has(node.id))

            if (roots.length > 0) {
                definition.value.edges.push({ id: nanoid(10), from: newNodeId, to: roots[0].id, handle: 'default' })
            }
        } else if (edgeIndex !== -1) {
            const existingEdge = definition.value.edges[edgeIndex]
            const previousTargetId = existingEdge.to

            definition.value.edges[edgeIndex] = { id: nanoid(10), from: afterNodeId, to: newNodeId, handle }
            definition.value.edges.push({ id: nanoid(10), from: newNodeId, to: previousTargetId, handle: 'default' })
        } else {
            definition.value.edges.push({ id: nanoid(10), from: afterNodeId, to: newNodeId, handle })
        }

        // A loop node is never alone: auto-create its paired loop_end as the
        // terminator of the `loop` branch. New body nodes insert before it
        // (standard insert-after-handle wiring), and it is removed with the loop.
        if (type === 'loop') {
            const loopEndId = nanoid(10)
            definition.value.nodes.push({
                id:      loopEndId,
                type:    'loop_end',
                version: 1,
                config:  { loop_node_id: newNodeId },
            })
            definition.value.edges.push({ id: nanoid(10), from: newNodeId, to: loopEndId, handle: 'loop' })
        }

        return newNodeId
    }

    /**
     * Collect every node id inside a loop body — reachable from the loop's
     * `loop` handle, stopping at the paired loop_end (and never re-entering
     * the loop node itself).
     */
    function collectLoopBodyIds(loopId: string, loopEndId: string | null): string[] {
        const out = new Set<string>()
        const queue = definition.value.edges
            .filter((edge) => edge.from === loopId && (edge.handle ?? 'default') === 'loop')
            .map((edge) => edge.to)

        while (queue.length > 0) {
            const id = queue.shift()!
            if (id === loopId || id === loopEndId || out.has(id)) continue
            out.add(id)
            for (const edge of definition.value.edges.filter((e) => e.from === id)) {
                if (edge.to !== loopId && edge.to !== loopEndId) queue.push(edge.to)
            }
        }

        return [...out]
    }

    /**
     * Remove a loop construct wholesale: the loop node, its auto-managed
     * loop_end, and the entire loop body. The flow is bridged from the loop's
     * incoming edge to its `default` (exit) continuation.
     */
    function deleteLoop(loopId: string): boolean {
        const selectionStore = useSelectionStore()

        snapshot()

        const loopEndId = definition.value.nodes
            .find((n) => n.type === 'loop_end' && (n.config?.loop_node_id as string | undefined) === loopId)?.id ?? null

        const bodyIds     = collectLoopBodyIds(loopId, loopEndId)
        const incoming    = definition.value.edges.find((e) => e.to === loopId) ?? null
        const defaultExit = definition.value.edges
            .find((e) => e.from === loopId && (e.handle ?? 'default') === 'default') ?? null

        const toRemove = new Set<string>([loopId, ...bodyIds, ...(loopEndId ? [loopEndId] : [])])

        definition.value.nodes = definition.value.nodes.filter((n) => !toRemove.has(n.id))
        definition.value.edges = definition.value.edges.filter((e) => !toRemove.has(e.from) && !toRemove.has(e.to))

        if (incoming && defaultExit) {
            definition.value.edges.push({
                id:     nanoid(10),
                from:   incoming.from,
                to:     defaultExit.to,
                handle: incoming.handle ?? 'default',
            })
        }

        if (selectionStore.selectedNodeId && toRemove.has(selectionStore.selectedNodeId)) {
            selectionStore.clear()
        }

        return true
    }

    /**
     * Everything hanging off a node's named (non-default) handles — the button,
     * rule, success/error or loop branches it owns. Empty for a plain linear
     * node, which is exactly when {@link deleteNode} can bridge and delete on
     * its own.
     */
    function collectBranchDescendantIds(nodeId: string): string[] {
        const out   = new Set<string>()
        const queue = definition.value.edges
            .filter((edge) => edge.from === nodeId && (edge.handle ?? 'default') !== 'default')
            .map((edge) => edge.to)

        while (queue.length > 0) {
            const id = queue.shift()!
            if (id === nodeId || out.has(id)) continue
            out.add(id)
            for (const edge of definition.value.edges.filter((e) => e.from === id)) {
                if (edge.to !== nodeId) queue.push(edge.to)
            }
        }

        return [...out]
    }

    /**
     * Delete a branching node together with its whole branch subtree, bridging
     * the flow from the node's incoming edge to its `default` continuation.
     *
     * {@link deleteNode} refuses this case on purpose — dropping the node alone
     * would strand its branches — so callers confirm the cascade with the user
     * and come here.
     */
    function deleteNodeWithBranches(nodeId: string): boolean {
        if (readOnly.value) return false
        const target = definition.value.nodes.find((n) => n.id === nodeId) ?? null

        if (!target || target.type === 'loop_end') return false
        if (target.type === 'loop') return deleteLoop(nodeId)

        const descendants = collectBranchDescendantIds(nodeId)

        if (descendants.length === 0) return deleteNode(nodeId)

        const selectionStore = useSelectionStore()

        snapshot()

        const incoming    = definition.value.edges.find((e) => e.to === nodeId) ?? null
        const defaultExit = definition.value.edges
            .find((e) => e.from === nodeId && (e.handle ?? 'default') === 'default') ?? null

        const toRemove = new Set<string>([nodeId, ...descendants])

        definition.value.nodes = definition.value.nodes.filter((n) => !toRemove.has(n.id))
        definition.value.edges = definition.value.edges.filter((e) => !toRemove.has(e.from) && !toRemove.has(e.to))

        if (incoming && defaultExit && !toRemove.has(defaultExit.to)) {
            definition.value.edges.push({
                id:     nanoid(10),
                from:   incoming.from,
                to:     defaultExit.to,
                handle: incoming.handle ?? 'default',
            })
        }

        if (selectionStore.selectedNodeId && toRemove.has(selectionStore.selectedNodeId)) {
            selectionStore.clear()
        }

        // The canvas may be standing inside a branch that no longer exists.
        if (selectionStore.activeBranch.some((segment) => toRemove.has(segment))) {
            selectionStore.clearBranch()
        }

        return true
    }

    function deleteNode(nodeId: string): boolean {
        if (readOnly.value) return false
        const selectionStore = useSelectionStore()

        if (!nodeId) {
            return false
        }

        const target = definition.value.nodes.find((n) => n.id === nodeId) ?? null

        // loop_end is auto-managed — it can only be removed by deleting its loop.
        if (target?.type === 'loop_end') {
            return false
        }

        // Deleting a loop tears down the whole construct (loop + body + loop_end).
        if (target?.type === 'loop') {
            return deleteLoop(nodeId)
        }

        const incomingEdges = definition.value.edges.filter((edge) => edge.to === nodeId)
        const outgoingDefaultEdges = definition.value.edges.filter(
            (edge) => edge.from === nodeId && (edge.handle ?? 'default') === 'default',
        )
        const hasNonDefaultOutgoingEdges = definition.value.edges.some(
            (edge) => edge.from === nodeId && (edge.handle ?? 'default') !== 'default',
        )

        if (hasNonDefaultOutgoingEdges || incomingEdges.length > 1 || outgoingDefaultEdges.length > 1) {
            return false
        }

        snapshot()

        const incomingEdge = incomingEdges[0] ?? null
        const outgoingEdge = outgoingDefaultEdges[0] ?? null

        definition.value.nodes = definition.value.nodes.filter((node) => node.id !== nodeId)
        definition.value.edges = definition.value.edges.filter((edge) => edge.from !== nodeId && edge.to !== nodeId)

        if (incomingEdge && outgoingEdge) {
            definition.value.edges.push({
                id: nanoid(10),
                from: incomingEdge.from,
                to: outgoingEdge.to,
                handle: incomingEdge.handle ?? 'default',
            })
        }

        if (selectionStore.selectedNodeId === nodeId) {
            selectionStore.clear()
        }

        return true
    }

    /**
     * Hard-remove a batch of nodes and every edge incident on them.
     *
     * Unlike {@link deleteNode}, this does NOT bridge incoming and outgoing
     * default edges — callers use this when the nodes are unreachable and
     * any inbound edge from a still-living node is itself part of the
     * problem (e.g. a `default` edge from a terminal `send_message`).
     * Bridging in that case would resurrect the broken edge.
     */
    function removeNodes(nodeIds: string[]): boolean {
        if (readOnly.value) return false
        if (nodeIds.length === 0) return false

        const targetSet = new Set(nodeIds)
        const present   = definition.value.nodes.some((node) => targetSet.has(node.id))
        if (!present) return false

        snapshot()

        const selectionStore = useSelectionStore()

        definition.value.nodes = definition.value.nodes.filter((node) => !targetSet.has(node.id))
        definition.value.edges = definition.value.edges.filter(
            (edge) => !targetSet.has(edge.from) && !targetSet.has(edge.to),
        )

        if (selectionStore.selectedNodeId && targetSet.has(selectionStore.selectedNodeId)) {
            selectionStore.clear()
        }

        return true
    }

    /**
     * Re-parent the head of an existing chain under a different
     * (sourceNodeId, handle) slot. The rest of the chain travels with
     * it untouched.
     *
     * If the destination handle already has a child, the chain is
     * appended at the END of that destination's existing `default`-tail
     * — nothing gets clobbered. The original incoming edge of the head
     * is removed in the same snapshot so Undo restores both halves.
     */

  /**
   * Re-parent a single node — the moving node detaches from its
   * current slot, the gap it leaves behind is bridged (predecessor
   * → default-successor), and the node lands at the chosen
   * destination as a leaf of the picked branch.
   *
   * Non-default outgoing edges (button branches, condition rules)
   * travel WITH the node since those are part of its identity — a
   * SendMessage with buttons doesn't make sense without its button
   * subtrees, a condition without its rule branches doesn't either.
   *
   * @see moveChain for the variant that takes every descendant —
   *       including the default-successor — along for the ride.
   */
  /**
   * Pass `targetNodeId = null` to promote the moving node to the
   * flow entry — the current entry becomes its default successor.
   */
  function moveNode(movingId: string, targetNodeId: string | null, handle: string): boolean {
    if (readOnly.value) return false
    if (!movingId || movingId === targetNodeId) return false

    const movingExists = definition.value.nodes.some((node) => node.id === movingId)
    if (!movingExists) return false

    if (targetNodeId !== null) {
      const targetExists = definition.value.nodes.some((node) => node.id === targetNodeId)
      if (!targetExists) return false
    }

    snapshot()

    const incoming = definition.value.edges.find((edge) => edge.to === movingId)
    const outgoingDefault = definition.value.edges.find(
      (edge) => edge.from === movingId && (edge.handle ?? 'default') === 'default',
    )

    // Root mode (targetNodeId === null): the moving node becomes
    // the new entry; the current root takes its place as the new
    // node's default-successor.
    if (targetNodeId === null) {
      // Detach moving node's incoming + outgoing default. Keep
      // non-default outgoing (button branches travel along).
      definition.value.edges = definition.value.edges.filter((edge) => {
        if (edge.to === movingId) return false
        return !(edge.from === movingId && (edge.handle ?? 'default') === 'default');

      })

      // Bridge old gap so the chain we left keeps flowing.
      if (incoming && outgoingDefault) {
        definition.value.edges.push({
          id: nanoid(10),
          from: incoming.from,
          to: outgoingDefault.to,
          handle: incoming.handle ?? 'default',
        })
      }

      // Find the current entry (root with no incoming edge,
      // excluding the moving node itself) and chain it under
      // the new entry.
      const incomingByTarget = new Set(definition.value.edges.map((edge) => edge.to))
      const currentRoot = definition.value.nodes.find(
        (n) => n.id !== movingId && !incomingByTarget.has(n.id),
      )
      if (currentRoot) {
        definition.value.edges.push({
          id: nanoid(10),
          from: movingId,
          to: currentRoot.id,
          handle: 'default',
        })
      }

      return true
    }

    // Existing occupant of the destination slot — we splice the
    // moving node in front of it, so this becomes the moving
    // node's new default-successor.
    const destOccupant = definition.value.edges.find(
      (edge) => edge.from === targetNodeId && (edge.handle ?? 'default') === handle,
    )

    // Detach: drop the broken incoming, the outgoing default edge
    // (its target becomes the gap-fill), and the destination slot's
    // existing edge (we're replacing it with the spliced chain).
    // Non-default outgoing edges of the moving node stay attached.
    definition.value.edges = definition.value.edges.filter((edge) => {
      if (edge.to === movingId) return false
      if (edge.from === movingId && (edge.handle ?? 'default') === 'default') return false
      return !(edge.from === targetNodeId && (edge.handle ?? 'default') === handle);

    })

    // Bridge the original gap so the linear chain keeps flowing.
    if (incoming && outgoingDefault) {
      definition.value.edges.push({
        id: nanoid(10),
        from: incoming.from,
        to: outgoingDefault.to,
        handle: incoming.handle ?? 'default',
      })
    }

    // Splice: dest → movingNode at the picked handle.
    definition.value.edges.push({
      id: nanoid(10),
      from: targetNodeId,
      to: movingId,
      handle,
    })

    // If the slot was occupied, reattach the old occupant as the
    // moving node's default-successor — the user wanted the node
    // to live AT this slot, not past everything that was there.
    if (destOccupant) {
      definition.value.edges.push({
        id: nanoid(10),
        from: movingId,
        to: destOccupant.to,
        handle: 'default',
      })
    }

    return true
  }

  /**
   * Pass `sourceNodeId = null` to promote the chain head to the flow
   * entry — current entry latches onto the chain's tail.
   */
  function moveChain(headNodeId: string, sourceNodeId: string | null, handle: string): boolean {
    if (readOnly.value) return false
    if (!headNodeId || headNodeId === sourceNodeId) return false

        const headExists = definition.value.nodes.some((node) => node.id === headNodeId)
    if (!headExists) return false

    if (sourceNodeId !== null) {
      const sourceExists = definition.value.nodes.some((node) => node.id === sourceNodeId)
      if (!sourceExists) return false
    }

    // Walk the moving chain's own default tail — that's where the
    // destination's previous occupant will reattach after splice.
    // Stops at the first cycle or terminal so we don't follow
    // graphs the engine wouldn't have followed either.
    let chainTailId = headNodeId
    const chainVisited = new Set<string>([headNodeId])
        while (true) {
            const next = definition.value.edges.find(
              (edge) => edge.from === chainTailId && (edge.handle ?? 'default') === 'default',
            )
            if (!next) break
          if (chainVisited.has(next.to)) break
          chainVisited.add(next.to)
          chainTailId = next.to
        }

    // Refuse if the destination sits anywhere inside the chain we
    // would otherwise relocate — that's a cycle.
    if (sourceNodeId !== null && chainVisited.has(sourceNodeId)) return false

        snapshot()

    // Root mode: drop the chain's inbound edge and chain the
    // existing entry under the chain's tail.
    if (sourceNodeId === null) {
      definition.value.edges = definition.value.edges.filter(
        (edge) => edge.to !== headNodeId,
      )
      const incomingByTarget = new Set(definition.value.edges.map((edge) => edge.to))
      const currentRoot = definition.value.nodes.find(
        (n) => !chainVisited.has(n.id) && !incomingByTarget.has(n.id),
      )
      if (currentRoot) {
        definition.value.edges.push({
          id: nanoid(10),
          from: chainTailId,
          to: currentRoot.id,
          handle: 'default',
        })
      }
      return true
    }

    const destOccupant = definition.value.edges.find(
      (edge) => edge.from === sourceNodeId && (edge.handle ?? 'default') === handle,
        )

    // Drop the broken inbound edge to the chain head (if any) and
    // the destination slot's existing edge — we're splicing the
    // chain in between.
    definition.value.edges = definition.value.edges.filter((edge) => {
      if (edge.to === headNodeId) return false

      return !(edge.from === sourceNodeId && (edge.handle ?? 'default') === handle);
    })

    // Splice: dest → chain head at the picked handle.
        definition.value.edges.push({
            id: nanoid(10),
          from: sourceNodeId,
            to: headNodeId,
          handle,
        })

    // If the slot had a child, reattach it after the chain's tail.
    if (destOccupant) {
      definition.value.edges.push({
        id: nanoid(10),
        from: chainTailId,
        to: destOccupant.to,
        handle: 'default',
      })
    }

        return true
    }

    function moveNodeUp(nodeId: string) {
        if (readOnly.value) return
        const node = definition.value.nodes.find((n) => n.id === nodeId)
        if (!node) return
        // Terminal nodes (end, send_message with buttons / reply keyboard)
        // must always sit at the tail of their chain — lifting them would
        // strand whatever was last, see `nodeMustBeLast` for the contract.
        if (nodeMustBeLast(node)) return

        const incomingEdge = definition.value.edges.find((edge) => edge.to === nodeId)
        if (!incomingEdge) {
            return
        }

        snapshot()
        swapAdjacentNodes(incomingEdge.from, nodeId)
    }

    function moveNodeDown(nodeId: string) {
        if (readOnly.value) return
        const outgoingEdge = definition.value.edges.find(
            (edge) => edge.from === nodeId && (edge.handle ?? 'default') === 'default',
        )
        if (!outgoingEdge) {
            return
        }

        // Refuse to demote a terminator by swapping it backwards — see
        // `nodeMustBeLast` for the set of types that have to stay last.
        const successor = definition.value.nodes.find((n) => n.id === outgoingEdge.to)
        if (successor && nodeMustBeLast(successor)) return

        snapshot()
        swapAdjacentNodes(nodeId, outgoingEdge.to)
    }

    function swapAdjacentNodes(firstId: string, secondId: string) {
        const beforeFirst = definition.value.edges.find((edge) => edge.to === firstId)
        const between = definition.value.edges.find(
            (edge) => edge.from === firstId && edge.to === secondId && (edge.handle ?? 'default') === 'default',
        )
        const afterSecond = definition.value.edges.find(
            (edge) => edge.from === secondId && (edge.handle ?? 'default') === 'default',
        )

        if (!between) {
            return
        }

        if (beforeFirst) {
            beforeFirst.to = secondId
        }
        between.from = secondId
        between.to = firstId
        if (afterSecond) {
            afterSecond.from = firstId
        }
    }

    /**
     * Merges a partial config patch into existing node config.
     * For send_message nodes, automatically removes edges whose handle references
     * a button that no longer exists after the patch.
     */
    /**
     * Point a `template` node at a published template: writes the id and the
     * outputs snapshot, and drops edges leaving through handles the new template
     * does not have (their targets stay in the draft as unreachable chains the
     * canvas lists, so nothing is deleted silently).
     */
    function selectTemplate(nodeId: string, templateId: string) {
        if (readOnly.value) return
        const node = definition.value.nodes.find((n) => n.id === nodeId)
        const template = availableTemplates.value.find((t) => t.id === templateId)
        if (!node || !template) return

        snapshot()
        const patch = templateSelectionPatch(template)
        const previousId = node.config?.template_flow_id
        node.config = {...(node.config ?? {}), ...patch}
        // Values belong to the previous template's parameters; the same template keeps them.
        if (previousId !== templateId) {
            delete node.config.parameter_values
        }

        const dropped = new Set(edgesToDropAfterReselect(definition.value.edges, nodeId, patch.outputs).map((e) => e.id))
        if (dropped.size > 0) {
            definition.value.edges = definition.value.edges.filter((e) => !dropped.has(e.id))
        }
    }

    /**
     * Replace the template-parameter declarations of a node of a template draft.
     * The node-level `parameters` key is removed when the list is empty.
     */
    function setNodeParameters(nodeId: string, parameters: TemplateParameterDeclaration[]) {
        if (readOnly.value) return
        const node = definition.value.nodes.find((n) => n.id === nodeId)
        if (!node) return

        snapshot()
        if (parameters.length === 0) {
            delete node.parameters
        } else {
            node.parameters = parameters.map((p) => ({key: p.key, label: p.label ?? null, field: p.field}))
        }
    }

    function updateNodeConfig(nodeId: string, patch: NodeConfig) {
        if (readOnly.value) return
        const node = definition.value.nodes.find((n) => n.id === nodeId)
        if (!node) return

        const merged: NodeConfig = { ...(node.config ?? {}), ...patch }
        for (const key of Object.keys(patch)) {
            if ((patch as Record<string, unknown>)[key] === undefined) {
                delete (merged as Record<string, unknown>)[key]
            }
        }
        node.config = merged

        // A removed button takes its branch along; the node's fixed exits stay wired.
        const fixedHandles = BUTTON_NODE_FIXED_HANDLES[node.type]
        if (fixedHandles !== undefined && Array.isArray(patch.buttons)) {
            const validHandles = new Set(
                (patch.buttons as Array<{ id?: string }>).map((b) => b.id).filter(Boolean),
            )
            definition.value.edges = definition.value.edges.filter((edge) => {
                if (edge.from !== nodeId) return true
                const handle = edge.handle ?? 'default'
                return fixedHandles.includes(handle) || validHandles.has(handle)
            })
        }

        syncTerminalEnd(nodeId)
    }

    /**
     * Keep the automatic End in step with the node the author just edited.
     *
     * Wiring buttons (or a reply keyboard) turns a node terminal: it now exits
     * through its branches, and the plain End that used to follow can never
     * run. Drop it rather than parking it in the "unreachable" block — it is
     * platform scaffolding, not authored intent. Undo the edit and
     * {@link healTerminalEnd} puts the End back.
     */
    function syncTerminalEnd(nodeId: string) {
        const node = definition.value.nodes.find((n) => n.id === nodeId)
        if (!node) return

        if (!nodeMustBeLast(node)) {
            healTerminalEnd(definition.value)

            return
        }

        const exit = definition.value.edges
            .find((edge) => edge.from === nodeId && (edge.handle ?? 'default') === 'default')
        if (!exit) return

        const tail = definition.value.nodes.find((n) => n.id === exit.to)

        // Only a bare, single-parent End goes quietly. A richer tail is real
        // work the author may still want to rescue, so it stays visible.
        if (!tail || tail.type !== 'end') return
        if (definition.value.edges.some((edge) => edge.from === tail.id)) return
        if (definition.value.edges.filter((edge) => edge.to === tail.id).length > 1) return

        definition.value.nodes = definition.value.nodes.filter((n) => n.id !== tail.id)
        definition.value.edges = definition.value.edges.filter(
            (edge) => edge.from !== tail.id && edge.to !== tail.id,
        )

        const selectionStore = useSelectionStore()
        if (selectionStore.selectedNodeId === tail.id) {
            selectionStore.clear()
        }
    }

    /**
     * True when the node sits inside any loop body (reachable from a loop's
     * `loop` handle, before its loop_end). Used by Input/Assign configs to
     * default the "store as list" toggle on for accumulation inside loops.
     */
    function isNodeInLoopBody(nodeId: string): boolean {
        const loops = definition.value.nodes.filter((n) => n.type === 'loop')
        for (const loop of loops) {
            const loopEndId = definition.value.nodes
                .find((n) => n.type === 'loop_end' && (n.config?.loop_node_id as string | undefined) === loop.id)?.id ?? null
            if (collectLoopBodyIds(loop.id, loopEndId).includes(nodeId)) {
                return true
            }
        }
        return false
    }

    // Mark the flow dirty on any post-hydration mutation of definition or
    // trigger. Cleared again by `setSaveStatus('saved')` and by `init()`.
    watch(
        [definition, triggers],
        () => {
            if (hydrated) {
                isDirty.value = true
            }
        },
        { deep: true },
    )

    return {
        flowId,
        flowName,
        draftVersion,
        publishedVersion,
        definition,
        triggers,
        availableEvents,
        webhookEndpoints,
        setWebhookEndpoint,
        triggerStates,
        setTriggerStates,
        apiTrigger,
        registerDraftFlusher,
        flushDraft,
        contentBaseLanguage,
        availableLanguages,
        availableFlows,
        kind,
        isTemplate,
        availableTemplates,
        availableForms,
        usedBy,
        availableActions,
        availableCountries,
        tree,
        readOnly,
        readOnlyNotice,
        saveStatus,
        isDirty,
        activeTab,
        builderMode,
        validationResult,
        validationOpen,
        nodesWithErrors,
        undoStack,
        redoStack,
        init,
        enterReadOnly,
        setDraftVersion,
        setPublishedVersion,
        addTrigger,
        updateTrigger,
        deleteTrigger,
        setSaveStatus,
        setActiveTab,
        setBuilderMode,
        setValidationResult,
        closeValidation,
        undo,
        redo,
        updateNodeConfig,
        selectTemplate,
        setNodeParameters,
        insertNode,
        ensureBranchEnd,
        deleteNode,
        deleteNodeWithBranches,
        collectBranchDescendantIds,
        removeNodes,
        isNodeInLoopBody,
      moveNode,
        moveChain,
        moveNodeUp,
        moveNodeDown,
    }
})
