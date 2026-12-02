/**
 * Enumerate the outgoing slots a node exposes so callers (Move-to dialog,
 * orphan rescue, future DnD) can present them as drop targets. Stays
 * shape-driven — no runtime introspection — because the config object is
 * what the renderer and validator both consume.
 */

import {useTranslations} from '@builder/composables/useTranslations'
import {branchRuleLabel} from '@builder/utils/branchLabel'
import {readTemplateOutputs, templateOutputLabel} from '@builder/utils/templateNodes'

export interface NodeHandle {
  handle: string
  label: string
}

export interface FlowNodeLike {
  id: string
  type: string
  version?: number
  config?: Record<string, unknown> | null
}

export function nodeHandles(node: FlowNodeLike): NodeHandle[] {
  if (node.type === 'send_message') {
    return sendMessageHandles(node)
  }

  if (node.type === 'condition' || node.type === 'branch') {
    return conditionHandles(node)
  }

  if (node.type === 'end') {
    return []
  }

  // A template's reference node branches on the outputs of the template it
  // embeds (snapshot in config.outputs); an output node closes the template.
  if (node.type === 'template_output') {
    return []
  }

  if (node.type === 'template') {
    return readTemplateOutputs(node.config).map((o) => ({handle: o.name, label: templateOutputLabel(o)}))
  }

  if (node.type === 'input') {
    return inputHandles(node)
  }

  if (node.type === 'auth_request' && node.version === 2) {
    const {t} = useTranslations()
    return [
      {handle: 'authenticated', label: t('nodes.auth_request.outputs_authenticated')},
      {handle: 'failed',        label: t('nodes.auth_request.outputs_failed')},
    ]
  }

  if (node.type === 'subflow') {
    return [
      {handle: 'success',   label: 'Success'},
      {handle: 'cancelled', label: 'Cancelled'},
      {handle: 'failed',    label: 'Failed'},
    ]
  }

  if (node.type === 'call') {
    return [
      {handle: 'success', label: 'Success'},
      {handle: 'error',   label: 'Error'},
    ]
  }

  if (node.type === 'ask_person') {
    return askPersonHandles(node)
  }
  if (node.type === 'start_flow') {
    return [
      {handle: 'started',    label: 'Started'},
      {handle: 'busy',       label: 'Busy'},
      {handle: 'no_channel', label: 'No channel'},
      {handle: 'error',      label: 'Error'},
    ]
  }

  if (node.type === 'form') {
    return [
      {handle: 'submitted', label: 'Submitted'},
      {handle: 'timeout',   label: 'Timed out'},
      {handle: 'error',     label: 'Error'},
    ]
  }

  if (node.type === 'request_operator') {
    return [
      {handle: 'returned',  label: 'Operator finished'},
      {handle: 'cancelled', label: 'Cancelled'},
      {handle: 'timeout',   label: 'Timed out'},
    ]
  }

  return [{handle: 'default', label: 'Next'}]
}

/** One exit per answer button (handle = button id), then the timeout and the error exits. */
function askPersonHandles(node: FlowNodeLike): NodeHandle[] {
  const config = (node.config ?? {}) as Record<string, unknown>
  const buttons = Array.isArray(config.buttons) ? (config.buttons as Array<Record<string, unknown>>) : []
  const answers = buttons.map((btn, idx) => ({
    handle: String(btn.id ?? ''),
    label: buttonLabel(btn) || `Button ${idx + 1}`,
  })).filter((h) => h.handle !== '')

  return [...answers, {handle: 'timeout', label: 'Timed out'}, {handle: 'error', label: 'Error'}]
}

function sendMessageHandles(node: FlowNodeLike): NodeHandle[] {
  const config = (node.config ?? {}) as Record<string, unknown>
  const buttons = Array.isArray(config.buttons) ? (config.buttons as Array<Record<string, unknown>>) : []
  const isReply = config.keyboard_mode === 'reply'
  const hasKeyboard = config.content_type === 'text_with_keyboard'

  if (hasKeyboard && isReply) {
    // Reply keyboard is terminal — no outgoing slots.
    return []
  }

  if (hasKeyboard && buttons.length > 0) {
    return buttons.map((btn, idx) => ({
      handle: String(btn.id ?? ''),
      label: buttonLabel(btn) || `Button ${idx + 1}`,
    })).filter((h) => h.handle !== '')
  }

  return [{handle: 'default', label: 'Next'}]
}

function inputHandles(node: FlowNodeLike): NodeHandle[] {
  const config = (node.config ?? {}) as Record<string, unknown>
  const expectedType = config.expected_type as string | undefined
  const buttons = Array.isArray(config.buttons) ? (config.buttons as Array<Record<string, unknown>>) : []

  if (expectedType === 'confirm') {
    // Fixed yes/no handles — handle = button value ('yes' / 'no').
    const handles: NodeHandle[] = buttons.length > 0
      ? buttons.map((btn) => ({
          handle: String(btn.value ?? ''),
          label: buttonLabel(btn) || String(btn.value ?? ''),
        })).filter((h) => h.handle !== '')
      : [{handle: 'yes', label: 'Yes'}, {handle: 'no', label: 'No'}]
    handles.push({handle: 'invalid', label: 'Invalid'})
    return handles
  }

  if (expectedType === 'select' && buttons.length > 0) {
    // Per-button handles — handle = button UUID (stable across renames).
    const handles = buttons.map((btn, idx) => ({
      handle: String(btn.id ?? ''),
      label: buttonLabel(btn) || `Option ${idx + 1}`,
    })).filter((h) => h.handle !== '')
    handles.push({handle: 'invalid', label: 'Invalid'})
    return handles
  }

  return [
    {handle: 'default', label: 'Next'},
    {handle: 'invalid', label: 'Invalid'},
  ]
}

function conditionHandles(node: FlowNodeLike): NodeHandle[] {
  const config = (node.config ?? {}) as Record<string, unknown>
  const rules = Array.isArray(config.rules) ? (config.rules as Array<Record<string, unknown>>) : []
  const {t} = useTranslations()
  if (rules.length === 0) {
    return [{handle: 'true', label: 'true'}, {handle: 'false', label: 'false'}]
  }
  const named = rules.map((rule, idx) => {
    const handle = String(rule.handle ?? `branch_${idx}`)
    return {handle, label: branchRuleLabel(rule, idx, t)}
  })
  return [...named, {handle: 'default', label: t('nodes.branch.otherwise')}]
}

function buttonLabel(button: Record<string, unknown>): string {
  const raw = button.label
  if (!raw) return ''
  if (typeof raw === 'string') return raw
  if (typeof raw === 'object') {
    const values = Object.values(raw as Record<string, unknown>)
    return values.length > 0 ? String(values[0] ?? '') : ''
  }
  return String(raw)
}

/**
 * Collect node IDs reachable from `rootId`. The {@link withDefault}
 * flag mirrors the two move-modes:
 *
 *   - `false` (default, single-node move): only follow non-default
 *     outgoing handles. The default tail stays put when the node
 *     moves, so its nodes remain valid destinations.
 *   - `true` (move-with-descendants): follow every outgoing edge,
 *     since the whole subtree travels along.
 *
 * Used to exclude self + subtree from move-target lists so the author
 * can't re-parent a node under itself and create a cycle.
 */
export function descendantIds(
  rootId: string,
  edges: Array<{ from: string; to: string; handle?: string | null }>,
  withDefault = true,
): Set<string> {
  const result = new Set<string>([rootId])
  const stack = [rootId]
  while (stack.length > 0) {
    const current = stack.pop()!
    for (const edge of edges) {
      if (edge.from !== current) continue
      const handle = edge.handle ?? 'default'
      if (!withDefault && handle === 'default') continue
      if (result.has(edge.to)) continue
      result.add(edge.to)
      stack.push(edge.to)
    }
  }
  return result
}
