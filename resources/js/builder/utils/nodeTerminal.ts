/**
 * A node "must be last" when it has no default-handle exit path of its own
 * and is by contract the final step in the chain. Reordering must never
 * push another node behind it, otherwise the published flow becomes
 * unreachable past the terminator.
 *
 * Currently covers:
 *   - `end` nodes: hard terminator regardless of config.
 *   - `send_message` with inline buttons: exits via per-button branches.
 *   - `send_message` with reply keyboard: continuation is handled by a
 *     separate flow via keyword/trigger matching, this flow ends here.
 */
export interface TerminalCheckInput {
    type: string
    config?: Record<string, unknown> | null
}

export function nodeMustBeLast(node: TerminalCheckInput): boolean {
    if (node.type === 'end') return true

    // Loop end is the terminal of a loop body — the engine navigates back to the
    // parent loop from here, so nothing may follow it in the branch.
    if (node.type === 'loop_end') return true

    // Subflow is always terminal — continuation is only via success/cancelled/failed.
    if (node.type === 'subflow') return true

    // A template reference exits only through its template's outputs; an output
    // node closes the template. Neither has a default chain.
    if (node.type === 'template' || node.type === 'template_output') return true

    // Call is always terminal — continuation is only via success/error.
    if (node.type === 'call') return true

    // Ask person is always terminal — continuation is only via its answer buttons, timeout or error.
    if (node.type === 'ask_person') return true
    // Start flow is always terminal — continuation is only via started/busy/no_channel/error.
    if (node.type === 'start_flow') return true

    // Request operator is always terminal — continuation is only via returned/cancelled/timeout.
    if (node.type === 'request_operator') return true

    // Form is always terminal — continuation is only via submitted/timeout/error.
    if (node.type === 'form') return true

    // Branch/condition node is terminal when it has at least one rule —
    // continuation is only via named branch handles, not the default chain.
    if (node.type === 'branch' || node.type === 'condition') {
        const rules = Array.isArray(node.config?.rules) ? node.config!.rules as unknown[] : []
        return rules.length > 0
    }

    if (node.type !== 'send_message') return false

    const config = (node.config ?? {}) as Record<string, unknown>
    if (config.content_type !== 'text_with_keyboard') return false

    const mode = (config.keyboard_mode ?? 'inline') as string
    if (mode === 'reply') return true

    // Dynamic keyboard generates per-button handles at runtime — treat as
    // populated regardless of the static `buttons` array.
    if (config.dynamic_buttons !== null && config.dynamic_buttons !== undefined) return true

    const buttons = Array.isArray(config.buttons) ? (config.buttons as unknown[]) : []
    return buttons.length > 0
}
