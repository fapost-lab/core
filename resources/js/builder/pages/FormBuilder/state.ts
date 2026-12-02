import { optionOf } from '@shared/forms/localized'
import type { FormFieldSchema, LocalizedText } from '@shared/forms/schema'
import type { FormRecord } from './types'

/** What the editor changes and saves: the form's name and schema, and the version they were read at. */
export interface EditorState {
    name: string
    version: number
    schema: FormRecord['schema']
}

/** A text as a map by language: a plain string, which the domain allows, becomes the base language's text. */
function localized(text: LocalizedText, base: string): Record<string, string> {
    return typeof text === 'string' ? { [base]: text } : text
}

/** A field with every text and option in the shape the editor and the server's save work with. */
function normalizedField(field: FormFieldSchema, base: string): FormFieldSchema {
    const next: FormFieldSchema = { ...field, label: localized(field.label, base) }

    if (field.placeholder !== undefined) {
        next.placeholder = localized(field.placeholder, base)
    }

    if (field.options !== undefined) {
        next.options = field.options.map((raw) => {
            const option = optionOf(raw)

            return { ...option, label: localized(option.label, base) }
        })
    }

    return next
}

/**
 * A copy of a form from props, for the editor to change without touching the props. A form stored with plain-string
 * texts or options is a valid form but not one the save accepts back, so its texts become the base language's.
 */
export function stateFrom(form: FormRecord, base: string): EditorState {
    const schema = JSON.parse(JSON.stringify(form.schema)) as FormRecord['schema']

    return {
        name: form.name,
        version: form.version,
        schema: { ...schema, fields: schema.fields.map((field) => normalizedField(field, base)) },
    }
}

/**
 * Puts a saved form's fresh props into the editor's state. The server answers a save with a redirect to the same
 * page, and Inertia's `useForm` does not read props again: without this the next save would carry the old version
 * and be refused as stale. The schema is the server's normalized one, so the editor shows what was stored.
 */
export function applySaved(target: EditorState, fresh: FormRecord, base: string): void {
    const next = stateFrom(fresh, base)

    target.name = next.name
    target.version = next.version
    target.schema = next.schema
}
