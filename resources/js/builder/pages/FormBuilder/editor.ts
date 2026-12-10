import { optionOf } from '@shared/forms/localized'
import type {
    ConstraintKind,
    FieldTypeDescriptor,
    FormFieldSchema,
    FormOption,
    FormSchema,
    LocalizedText,
} from '@shared/forms/schema'

/**
 * The editor's logic without the screen: every function takes a schema or a field and returns a new one, so a
 * component only wires events to them. It knows no field type by name: what a type allows comes from its descriptor.
 */

const TOKEN_ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789'
const TOKEN_LENGTH = 8

/** Eight characters of `[a-z0-9]`, from the browser's random source when there is one. */
export function randomToken(length: number = TOKEN_LENGTH): string {
    const bytes = new Uint8Array(length)

    if (typeof globalThis.crypto?.getRandomValues === 'function') {
        globalThis.crypto.getRandomValues(bytes)
    } else {
        for (let position = 0; position < length; position++) {
            bytes[position] = Math.floor(Math.random() * 256)
        }
    }

    return Array.from(bytes, (byte) => TOKEN_ALPHABET[byte % TOKEN_ALPHABET.length]).join('')
}

function uniqueToken(prefix: string, taken: Iterable<string>): string {
    const used = new Set(taken)
    let candidate = prefix + randomToken()

    while (used.has(candidate)) {
        candidate = prefix + randomToken()
    }

    return candidate
}

/** A field id: `f_` and eight characters, not among `existingIds`. Never shown, never edited. */
export function newFieldId(existingIds: Iterable<string>): string {
    return uniqueToken('f_', existingIds)
}

/** An option value: `o_` and eight characters, not among `existing`. The contact never sees it. */
export function newOptionValue(existing: Iterable<string>): string {
    return uniqueToken('o_', existing)
}

/** Fills `:name` placeholders of a translated string. */
export function fill(text: string, params: Record<string, string | number>): string {
    return Object.entries(params).reduce((result, [name, value]) => result.split(`:${name}`).join(String(value)), text)
}

/** A text with `value` written in `base`, every other language kept; a plain string becomes the base language's text. */
export function setBaseText(text: LocalizedText | undefined | null, base: string, value: string): Record<string, string> {
    if (text !== null && typeof text === 'object') {
        return { ...text, [base]: value }
    }

    return { [base]: value }
}

/** What a text says in `base`: a plain string is the base language's text. */
export function baseTextOf(text: LocalizedText | undefined | null, base: string): string {
    if (typeof text === 'string') {
        return text
    }

    const value = text?.[base]

    return typeof value === 'string' ? value : ''
}

function emptyOption(existingValues: string[], base: string): FormOption {
    return { value: newOptionValue(existingValues), label: { [base]: '' } }
}

/** The field's options as `{value, label}`, a plain string option turned into one. */
export function optionsOf(field: FormFieldSchema): FormOption[] {
    return (field.options ?? []).map(optionOf)
}

/** A field of a type, with nothing set but what the type needs: an empty label, and one empty option when it has options. */
export function newField(descriptor: FieldTypeDescriptor, base: string, takenIds: Iterable<string>): FormFieldSchema {
    const field: FormFieldSchema = {
        id: newFieldId(takenIds),
        type: descriptor.type,
        label: { [base]: '' },
        required: false,
    }

    if (descriptor.hasOptions) {
        field.options = [emptyOption([], base)]
    }

    return field
}

/** The schema with a new field of the type at the end, and the new field's id to select. */
export function addField(schema: FormSchema, descriptor: FieldTypeDescriptor, base: string): { schema: FormSchema; id: string } {
    const field = newField(descriptor, base, schema.fields.map((existing) => existing.id))

    return { schema: { ...schema, fields: [...schema.fields, field] }, id: field.id }
}

export function removeField(schema: FormSchema, index: number): FormSchema {
    return { ...schema, fields: schema.fields.filter((_, position) => position !== index) }
}

/** Moves a field one step up (-1) or down (1); at the end of the list the schema comes back unchanged. */
export function moveField(schema: FormSchema, index: number, direction: -1 | 1): FormSchema {
    const target = index + direction

    if (index < 0 || index >= schema.fields.length || target < 0 || target >= schema.fields.length) {
        return schema
    }

    const fields = [...schema.fields]
    ;[fields[index], fields[target]] = [fields[target], fields[index]]

    return { ...schema, fields }
}

/** Replaces the field at `index`. */
export function replaceField(schema: FormSchema, index: number, field: FormFieldSchema): FormSchema {
    return { ...schema, fields: schema.fields.map((existing, position) => (position === index ? field : existing)) }
}

/**
 * The field as another type: its id, label and required flag stay; its validation resets, as a constraint of one type
 * means nothing to another; options go when the type has none, and a type with options gets one when it has none.
 */
export function changeType(field: FormFieldSchema, descriptor: FieldTypeDescriptor, base: string): FormFieldSchema {
    const { validation: _validation, options, placeholder, ...kept } = field
    const next: FormFieldSchema = { ...kept, type: descriptor.type }

    if (descriptor.hasPlaceholder && placeholder !== undefined) {
        next.placeholder = placeholder
    }

    if (descriptor.hasOptions) {
        next.options = options !== undefined && options.length > 0 ? options : [emptyOption([], base)]
    }

    return next
}

/** The field with its label or placeholder written in the base language; a placeholder that says nothing in any language is dropped. */
export function setFieldText(field: FormFieldSchema, name: 'label' | 'placeholder', base: string, value: string): FormFieldSchema {
    const text = setBaseText(field[name], base, value)

    if (name === 'placeholder' && Object.values(text).every((entry) => entry.trim() === '')) {
        const { placeholder: _placeholder, ...rest } = field

        return rest
    }

    return { ...field, [name]: text }
}

export function setRequired(field: FormFieldSchema, required: boolean): FormFieldSchema {
    return { ...field, required }
}

/** The field with a constraint set, or removed when `value` is null; an empty validation is removed altogether. */
export function setConstraint(field: FormFieldSchema, name: string, value: number | string | boolean | string[] | null): FormFieldSchema {
    const validation = { ...(field.validation ?? {}) }

    if (value === null) {
        delete validation[name]
    } else {
        validation[name] = value
    }

    if (Object.keys(validation).length === 0) {
        const { validation: _validation, ...rest } = field

        return rest
    }

    return { ...field, validation }
}

/**
 * What an input's raw text means for a constraint of a kind: null for nothing (the constraint is not set), else the
 * typed value. A number that is not valid for its kind is still returned as a number, so the schema check names it;
 * NaN and the empty string are never sent.
 */
export function constraintFromInput(kind: ConstraintKind, raw: string): number | string | boolean | null {
    if (kind === 'type_groups') {
        return null
    }

    const text = raw.trim()

    if (text === '') {
        return null
    }

    switch (kind) {
        case 'count':
        case 'number': {
            const number = Number(text)

            return Number.isFinite(number) ? number : null
        }
        case 'country':
            return text.toUpperCase()
        case 'flag':
            return text === 'true'
        case 'pattern':
            return raw
    }
}

/**
 * The field with one group of a `type_groups` constraint ticked or unticked; the list keeps the order of `known`, and
 * is removed altogether when no group is left, which means the field's default groups.
 */
export function toggleTypeGroup(field: FormFieldSchema, name: string, group: string, on: boolean, known: string[]): FormFieldSchema {
    const stored = field.validation?.[name]
    const current = Array.isArray(stored) ? (stored as string[]) : []
    const next = known.filter((candidate) => (candidate === group ? on : current.includes(candidate)))

    return setConstraint(field, name, next.length === 0 ? null : next)
}

/** The text an input shows for a stored constraint value. */
export function constraintToInput(value: unknown): string {
    return typeof value === 'number' || typeof value === 'string' ? String(value) : ''
}

export function addOption(field: FormFieldSchema, base: string): FormFieldSchema {
    const options = optionsOf(field)

    return { ...field, options: [...options, emptyOption(options.map((option) => option.value), base)] }
}

export function removeOption(field: FormFieldSchema, index: number): FormFieldSchema {
    return { ...field, options: optionsOf(field).filter((_, position) => position !== index) }
}

export function setOptionLabel(field: FormFieldSchema, index: number, base: string, value: string): FormFieldSchema {
    return {
        ...field,
        options: optionsOf(field).map((option, position) => (
            position === index ? { ...option, label: setBaseText(option.label, base, value) } : option
        )),
    }
}
