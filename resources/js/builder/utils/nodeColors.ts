export interface NodeColorScheme {
    bg: string
    color: string
    icon: string
}

// Emoji-based glyphs are intentionally distinct per node type — the previous
// minimalist Unicode arrows (⇀ / ⇌ / ⇡) blended into each other and forced
// authors to read the label every time. Emoji render at a meaningful size,
// have unique silhouettes, and are colour-aware on every modern OS.
//
// When adding a new node type: pick an emoji that's recognisable at small
// sizes (no overly detailed glyphs) and not already used. Keep the bg/color
// pair aligned with semantic colour groups:
//   sky    — outbound / messaging
//   sage   — input / data capture / state mutation
//   amber  — branching / control flow
//   plum   — timing / waiting
//   rose   — terminal / errors
//   slate  — utility / system
export const NODE_TYPE_COLORS: Record<string, NodeColorScheme> = {
    // Messaging / outbound
    send_message:  { bg: 'var(--sky-bg)',    color: 'var(--sky)',    icon: '💬' },

    // Input / data capture / mutation
    input:         { bg: 'var(--sage-bg)',   color: 'var(--sage)',   icon: '❓' },
    assign:        { bg: 'var(--sage-bg)',   color: 'var(--sage)',   icon: '📝' },
    form:          { bg: 'var(--sage-bg)',   color: 'var(--sage)',   icon: '📋' },
    set_tag:       { bg: 'var(--sage-bg)',   color: 'var(--sage)',   icon: '🏷️' },

    // Control flow / branching
    condition:     { bg: 'var(--amber-bg)',  color: 'var(--amber)',  icon: '🔀' },
    branch:        { bg: 'var(--amber-bg)',  color: 'var(--amber)',  icon: '🔀' },

    // Timing
    delay:         { bg: 'var(--plum-bg)',          color: 'var(--plum)',       icon: '⏱️' },

    // Looping (control flow — iteration)
    loop:          { bg: 'var(--amber-bg)',  color: 'var(--amber)',  icon: '🔁' },
    loop_end:      { bg: 'var(--amber-bg)',  color: 'var(--amber)',  icon: '🔚' },

    // External / network
    call:          { bg: 'var(--sky-bg)',    color: 'var(--sky)',    icon: '🌐' },
    emit_event:    { bg: 'var(--sky-bg)',    color: 'var(--sky)',    icon: '📡' },
    webhook_response: { bg: 'var(--sky-bg)', color: 'var(--sky)',    icon: '↩️' },

    // Knowledge / RAG
    rag_query:     { bg: 'var(--orange-bg)',          color: 'var(--orange)',       icon: '🧠' },

    // Composition
    subflow:       { bg: 'var(--indigo-bg)',          color: 'var(--indigo)',       icon: '🪆' },

    template:        { bg: 'var(--indigo-bg)', color: 'var(--indigo)', icon: '🧩' },
    template_output: { bg: 'var(--rose-bg)',   color: 'var(--rose)',   icon: '📤' },

    // Access control / branching on auth result
    auth_request:  { bg: 'var(--amber-bg)',  color: 'var(--amber)',  icon: '🔐' },

    // Notify (staff / contacts)
    notify:        { bg: 'var(--blue-bg)',          color: 'var(--blue)',       icon: '🔔' },

    // Starts another flow as a conversation of a contact
    start_flow:    { bg: 'var(--indigo-bg)',          color: 'var(--indigo)',       icon: '🚀' },

    // Human handoff — waits for an operator
    request_operator: { bg: 'var(--blue-bg)',       color: 'var(--blue)',       icon: '🙋' },

    // Human in the loop — asks a person and waits for the pressed button
    ask_person:    { bg: 'var(--blue-bg)',          color: 'var(--blue)',       icon: '🙋' },

    // Terminal
    end:           { bg: 'var(--rose-bg)',   color: 'var(--rose)',   icon: '🛑' },

    // Annotation — builder-only note, stripped on publish
    comment:       { bg: 'var(--note-bg)',          color: 'var(--note)',       icon: '🗒️' },

    // Types owned by a Solution ("<solution>.<node>") — no per-type entry yet.
    _extension:    { bg: 'var(--extension-bg)', color: 'var(--extension)', icon: '🧩' },

    _default:      { bg: 'var(--surface-2)', color: 'var(--text-2)', icon: '⚙️' },
}

export function nodeColors(type: string): NodeColorScheme {
    const own = NODE_TYPE_COLORS[type]
    if (own) return own

    return type.includes('.') ? NODE_TYPE_COLORS['_extension']! : NODE_TYPE_COLORS['_default']!
}
