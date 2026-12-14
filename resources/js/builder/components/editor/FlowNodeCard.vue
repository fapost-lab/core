<script setup lang="ts">
import {computed} from 'vue'
import {useSelectionStore} from '@builder/store/selectionStore'
import {useRegistryStore} from '@builder/store/registryStore'
import {useBuilderStore} from '@builder/store/builderStore'
import {nodeColors} from '@builder/utils/nodeColors'
import {nodeMustBeLast} from '@builder/utils/nodeTerminal'
import {useMoveNode} from '@builder/composables/useMoveNode'
import {useDeleteNode} from '@builder/composables/useDeleteNode'
import {fallbackTypeLabel, isNodeUnavailable, nodeAvailability, unavailableReason} from '@builder/utils/nodeAvailability'
import NodeIcon from '@builder/components/NodeIcon.vue'
import {useTranslations} from '@builder/composables/useTranslations'

const props = defineProps({
    treeNode: { type: Object, required: true },
    index:    { type: Number, default: null },
})

const {t} = useTranslations()
const selectionStore = useSelectionStore()
const registryStore  = useRegistryStore()
const builderStore   = useBuilderStore()

const isSelected = computed(() => selectionStore.selectedNodeId === props.treeNode.node.id)
const hasError   = computed(() => builderStore.nodesWithErrors.has(props.treeNode.node.id))
const colors     = computed(() => nodeColors(props.treeNode.node.type))
const handlerMeta = computed(() => registryStore.getByType(props.treeNode.node.type, props.treeNode.node.version))

const typeLabel = computed(() => {
    if (handlerMeta.value?.label) return handlerMeta.value.label
    return fallbackTypeLabel(props.treeNode.node.type)
})

const availability  = computed(() => nodeAvailability(props.treeNode.node.type, handlerMeta.value))
const unavailable   = computed(() => isNodeUnavailable(availability.value))
const unavailableText = computed(() => unavailableReason(availability.value, t))

/**
 * For `end` nodes, surface the configured completion status as a colour accent
 * on the card so authors can see at a glance whether a terminal marks success,
 * cancellation, or failure.
 */
const endStatus = computed<string | null>(() => {
    if (props.treeNode.node.type !== 'end') return null
    const cfg = (props.treeNode.node.config ?? {}) as Record<string, unknown>
    const raw = typeof cfg.status === 'string' ? cfg.status : 'success'
    return ['success', 'cancelled', 'failed'].includes(raw) ? raw : 'success'
})

const endStatusLabel = computed<string | null>(() =>
    endStatus.value ? endStatus.value.charAt(0).toUpperCase() + endStatus.value.slice(1) : null,
)

/**
 * Comment is an annotation node: its whole point is the note body, so the
 * card renders the raw text (line breaks kept) instead of a summary row.
 * Returns null for every other type.
 */
const commentText = computed<string | null>(() => {
    if (props.treeNode.node.type !== 'comment') return null
    const raw = (props.treeNode.node.config ?? {}).text
    return typeof raw === 'string' ? raw : ''
})

interface SummaryRow {
    key: string
    val: unknown
    mono?: boolean
    muted?: boolean
}

/** Compact summary rows for the card body */
const summaryRows = computed((): SummaryRow[] => {
    const node   = props.treeNode.node
    const config = node.config ?? {}
    const type   = node.type

    if (type === 'send_message') {
        const contentTypes = ['text', 'text_with_keyboard', 'image', 'document', 'video', 'voice']
        const rows = []
        const mediaHint = config.media_file?.name ?? (config.media_file_id ? t('nodes.send_message.card_media') : null)
        const text = config.text ?? config.caption ?? mediaHint ?? config.body ?? config.content_key ?? null
        const rawType = String(config.content_type ?? 'text')
        if (text) rows.push({ key: t('nodes.send_message.card_text'), val: typeof text === 'object' ? Object.values(text)[0] : text, mono: false })
        rows.push({ key: t('nodes.send_message.section_type'), val: contentTypes.includes(rawType) ? t(`nodes.send_message.content_types.${rawType}`) : rawType, muted: true })
        const btns = config.buttons?.length ?? 0
        if (btns > 0) rows.push({
            key: t('nodes.send_message.buttons'),
            val: t(btns === 1 ? 'nodes.send_message.card_buttons_one' : 'nodes.send_message.card_buttons_many').replace(':count', String(btns)),
            muted: true,
        })
        if (config.keyboard_mode === 'reply') rows.push({ key: t('nodes.send_message.card_mode'), val: t('nodes.send_message.card_reply'), muted: true })
        return rows
    }

    if (type === 'input') {
        const rows = []
        const v = config.variable as Record<string, unknown> | undefined
        if (v && typeof v === 'object' && v.name) {
            const isArray = v.type === 'array'
            const suffix  = isArray ? '[]' : ''
            const icon    = v.storage === 'contact' ? ' 💾' : ''
            rows.push({ key: t('nodes.input.card_variable'), val: `${String(v.name)}${suffix}${icon}`, mono: true })
        } else if (config.save_to) {
            rows.push({ key: t('nodes.input.card_variable'), val: config.save_to, mono: true })
        }
        if (config.expected_type) rows.push({ key: t('nodes.input.type'), val: t(`nodes.input.types.${config.expected_type}`), muted: true })
        return rows
    }

    if (type === 'loop') {
        const mode = config.mode === 'while' ? 'while' : 'counted'
        if (mode === 'counted') {
            const cs = config.count_source as Record<string, unknown> | undefined
            const n  = cs && cs.type === 'literal' ? String(cs.value ?? '?') : 'variable'
            return [{ key: 'Repeat', val: `× ${n}`, muted: false }]
        }
        return [{ key: 'Mode', val: 'while condition', muted: true }]
    }

    if (type === 'loop_end') {
        return [{ key: '↻', val: 'back to loop', muted: true }]
    }

    if (type === 'template_output') {
        const label = typeof config.label === 'string' ? config.label.trim() : ''
        const name  = typeof config.name === 'string' ? config.name.trim() : ''
        if (name === '') return [{ key: t('nodes.template_output.name'), val: t('nodes.template_output.unnamed'), muted: true }]
        const rows = [{ key: t('nodes.template_output.name'), val: name, mono: true }]
        if (label !== '') rows.push({ key: t('nodes.template_output.label'), val: label, mono: false })
        return rows
    }

    if (type === 'condition') {
        return config.expression ? [{ key: 'Expr', val: config.expression, mono: true }] : []
    }

    if (type === 'delay') {
        const val = config.seconds != null
            ? `${config.seconds}s`
            : config.duration ?? '—'
        return [{ key: 'Wait', val, muted: false }]
    }

    return []
})

function select() {
    selectionStore.toggle(props.treeNode.node.id)
}

function deleteNode() {
    deleteDialog.requestDelete(props.treeNode.node.id)
}

// loop_end is auto-managed: it lives and dies with its parent loop, so the
// per-card delete button is hidden (the store rejects the delete anyway).
const canDelete = computed(() => props.treeNode.node.type !== 'loop_end')

// A node can move up only if it has both an incoming edge AND its
// predecessor has its own incoming edge — i.e. it's not adjacent to the
// flow root. It can move down only along a linear `default` outgoing
// edge — branching/terminal nodes have no default-successor to swap with.
const canMoveUp = computed(() => {
    const node = props.treeNode.node
    // Always-last nodes (end, send_message with buttons / reply keyboard)
    // can't be lifted — moving them up would push another node behind a
    // terminator, breaking the chain semantics.
    if (nodeMustBeLast(node)) return false
    // Only a `default`-incoming edge represents a same-chain peer that
    // we can swap with. A non-default incoming means the node is the
    // first child of a branch (button / rule handle) — there's no
    // sibling above it in the same scope.
    const incoming = builderStore.definition.edges.find((edge) => edge.to === node.id)
    if (!incoming) {
        // Graph root with no incoming edge — only valid swap partner is
        // the rest of the root chain, which sits below. Up is N/A.
        return false
    }
    return (incoming.handle ?? 'default') === 'default'
})

const canMoveDown = computed(() => {
    const id = props.treeNode.node.id
    const out = builderStore.definition.edges.find(
        (edge) => edge.from === id && (edge.handle ?? 'default') === 'default',
    )
    if (!out) return false
    // If the immediate successor must stay last (end, terminal
    // send_message), swapping past it would demote the terminator —
    // refuse the move.
    const successor = builderStore.definition.nodes.find((n) => n.id === out.to)
    return !(successor && nodeMustBeLast(successor));

})

function moveUp() {
    builderStore.moveNodeUp(props.treeNode.node.id)
}

function moveDown() {
    builderStore.moveNodeDown(props.treeNode.node.id)
}

const moveDialog = useMoveNode()

const deleteDialog = useDeleteNode()
function openMoveDialog() {
    moveDialog.open(props.treeNode.node.id)
}
</script>

<template>
    <div class="node-card-wrap">
    <div
        :id="`node-card-${treeNode.node.id}`"
        class="node-card"
        :class="[
            {
                selected: isSelected,
                'has-error': hasError && !isSelected,
                'node-card--unavailable': unavailable,
            },
            endStatus ? `node-card--end node-card--end-${endStatus}` : null,
        ]"
        @click="select"
    >
        <div
            class="node-card-head"
            :style="endStatus ? undefined : { background: colors.bg, color: colors.color }"
        >
            <div class="node-type-icon"><NodeIcon :type="treeNode.node.type" /></div>
            <span class="node-type-label">{{ typeLabel }}</span>
            <span v-if="endStatusLabel" class="end-status-badge">{{ endStatusLabel }}</span>
            <div v-if="hasError" class="node-warn" :title="t('node_card.validation_error')">!</div>
            <span v-if="index != null" class="node-num">#{{ index }}</span>
            <button v-if="canDelete" class="node-delete-btn" :title="t('node_card.delete')" @click.stop="deleteNode">×</button>
        </div>

        <div v-if="unavailableText" class="node-card-body">
            <p class="node-unavailable-reason">{{ unavailableText }}</p>
        </div>

        <div v-else-if="commentText !== null" class="node-card-body">
            <p v-if="commentText.trim() !== ''" class="node-comment-text">{{ commentText }}</p>
            <p v-else class="node-comment-text node-comment-text--empty">Empty note — click to write one</p>
        </div>

        <div v-else-if="summaryRows.length > 0" class="node-card-body">
            <div
                v-for="row in summaryRows"
                :key="row.key"
                class="node-summary-row"
            >
                <span class="node-summary-key">{{ row.key }}</span>
                <span
                    class="node-summary-val"
                    :class="{ muted: row.muted }"
                    :style="row.mono ? { fontFamily: 'var(--font-mono)', fontSize: '12px' } : {}"
                >{{ typeof row.val === 'string' ? row.val.slice(0, 60) : row.val }}</span>
            </div>
        </div>
    </div>

    <div v-if="treeNode.node.type !== 'loop_end'" class="node-side-actions" @click.stop>
        <button
            class="node-side-btn"
            :title="t('node_card.move_up')"
            :disabled="!canMoveUp"
            @click.stop="moveUp"
        >↑</button>
        <button
            class="node-side-btn"
            :title="t('node_card.move_down')"
            :disabled="!canMoveDown"
            @click.stop="moveDown"
        >↓</button>
        <button
            v-if="treeNode.node.type !== 'end'"
            class="node-side-btn"
            :title="t('node_card.move_branch')"
            @click.stop="openMoveDialog"
        >⇆
        </button>
    </div>
    </div>
</template>

<style scoped>
/* Note body: authored line breaks are meaningful, and long notes wrap
   instead of being truncated the way summary rows are. */
.node-comment-text {
    margin: 0;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    font-size: 12.5px;
    line-height: 1.45;
    color: var(--text-2);
}

.node-comment-text--empty {
    font-style: italic;
    color: var(--text-3);
}
</style>
