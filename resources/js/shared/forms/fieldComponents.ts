import type { Component } from 'vue'
import CheckboxField from './fields/CheckboxField.vue'
import FileField from './fields/FileField.vue'
import InputField from './fields/InputField.vue'
import SelectField from './fields/SelectField.vue'

/**
 * How each field type is drawn for a contact: one entry per `App\Domains\Forms\Validation\FormFieldType` case. A text
 * input type carries its HTML input type, which must equal the server's `inputType()`; the parity test against
 * `tests/Fixtures/forms/schema-cases.json` fails when a type is added on one side only.
 */
export type FieldRenderer =
    | { kind: 'input'; component: Component; inputType: string }
    | { kind: 'select'; component: Component }
    | { kind: 'checkbox'; component: Component }
    | { kind: 'file'; component: Component }

export const FIELD_RENDERERS: Record<string, FieldRenderer> = {
    text: { kind: 'input', component: InputField, inputType: 'text' },
    number: { kind: 'input', component: InputField, inputType: 'number' },
    email: { kind: 'input', component: InputField, inputType: 'email' },
    phone: { kind: 'input', component: InputField, inputType: 'tel' },
    date: { kind: 'input', component: InputField, inputType: 'date' },
    select: { kind: 'select', component: SelectField },
    checkbox: { kind: 'checkbox', component: CheckboxField },
    file: { kind: 'file', component: FileField },
}

/** The renderer of a type; an unknown type (a newer schema than this build) is drawn as a plain text input. */
export function rendererOf(type: string): FieldRenderer {
    return FIELD_RENDERERS[type] ?? FIELD_RENDERERS.text
}
