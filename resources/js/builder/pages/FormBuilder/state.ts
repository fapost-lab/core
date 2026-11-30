import type { FormRecord } from './types'

/** What the editor changes and saves: the form's name and schema, and the version they were read at. */
export interface EditorState {
    name: string
    version: number
    schema: FormRecord['schema']
}

/** A copy of a form from props, for the editor to change without touching the props. */
export function stateFrom(form: FormRecord): EditorState {
    return {
        name: form.name,
        version: form.version,
        schema: JSON.parse(JSON.stringify(form.schema)) as FormRecord['schema'],
    }
}

/**
 * Puts a saved form's fresh props into the editor's state. The server answers a save with a redirect to the same
 * page, and Inertia's `useForm` does not read props again: without this the next save would carry the old version
 * and be refused as stale. The schema is the server's normalized one, so the editor shows what was stored.
 */
export function applySaved(target: EditorState, fresh: FormRecord): void {
    const next = stateFrom(fresh)

    target.name = next.name
    target.version = next.version
    target.schema = next.schema
}
