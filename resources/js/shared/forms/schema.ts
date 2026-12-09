/**
 * A form's schema as the server stores it (`App\Domains\Forms\Validation\FormField`), and the field type registry the
 * server describes it with (`FormFieldType`). Shared by the mini app, which renders a form for a contact, and the
 * schema editor, which checks a schema before the server does. The server is the authority: {@see schemaErrors} gives
 * the same first error as `FormSchemaRules` for every case in `tests/Fixtures/forms/schema-cases.json`.
 */

/** A text of a form: one string, or a text per language code, as flow content is. */
export type LocalizedText = string | Record<string, string>

export interface FormOption {
    /** What the answer holds, whatever the label's language; never translated. */
    value: string
    label: LocalizedText
}

export interface FormFieldSchema {
    id: string
    type: string
    label: LocalizedText
    required?: boolean
    placeholder?: LocalizedText
    /** A select's options; a plain string is an option whose value is its label. */
    options?: Array<FormOption | string>
    validation?: Record<string, unknown>
}

export interface FormSchema {
    fields: FormFieldSchema[]
}

/** An answer per field id: text for a text input or a select, a tick for a checkbox, the handles of the uploaded files for a file field. */
export type FormAnswers = Record<string, string | boolean | string[]>

/** How a constraint's value is checked, and which control an editor draws for it. */
export type ConstraintKind = 'count' | 'number' | 'flag' | 'pattern' | 'country' | 'type_groups'

/**
 * The file type groups of `App\Domains\Forms\Enums\FormFileTypeGroup`, which a `type_groups` constraint names, with
 * the MIME types of each (`config/forms.php`, `forms.uploads.groups`). The server judges a file by its content; the
 * types here only fill the file picker's `accept` hint.
 */
export const FILE_TYPE_GROUPS: Record<string, string[]> = {
    images: ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/heic', 'image/heif'],
    documents: [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation',
        'application/rtf',
        'text/rtf',
        'text/plain',
        'text/csv',
    ],
    audio: ['audio/mpeg', 'audio/ogg', 'audio/wav', 'audio/x-wav', 'audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/x-aac', 'audio/flac', 'audio/x-flac'],
    video: ['video/mp4', 'video/quicktime', 'video/webm', 'video/x-matroska', 'video/x-msvideo', 'video/3gpp'],
}

/** The groups a file field accepts when its author names none. */
export const DEFAULT_FILE_TYPE_GROUPS = ['images', 'documents']

export interface ConstraintDescriptor {
    name: string
    kind: ConstraintKind
    /** The staff label, when the server sends one. */
    label?: string
}

/** One field type as the server describes it; the client holds no list of types of its own. */
export interface FieldTypeDescriptor {
    type: string
    /** An HTML input type; null for a field that is not a text input. */
    inputType: string | null
    hasOptions: boolean
    hasPlaceholder: boolean
    constraints: ConstraintDescriptor[]
    label?: string
}

/** The codes of `App\Domains\Forms\Validation\FormSchemaError`. */
export type SchemaErrorCode =
    | 'fields_missing'
    | 'field_not_object'
    | 'id_invalid'
    | 'id_duplicate'
    | 'type_unknown'
    | 'required_not_bool'
    | 'validation_not_object'
    | 'constraint_invalid'
    | 'options_missing'
    | 'option_value_missing'
    | 'option_value_duplicate'

export interface SchemaError {
    code: SchemaErrorCode
    /** The field's position in `fields`; null for the list as a whole. */
    field: number | null
    /** The failed part of the field: `id`, `type`, `validation.min`, `options.2.value`. */
    attribute: string | null
}

function isObject(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value)
}

/** Whether a stored constraint value is of its kind. A PCRE pattern is only checked for being set: the server compiles it. */
export function acceptsConstraint(kind: ConstraintKind, value: unknown): boolean {
    switch (kind) {
        case 'count':
            return Number.isInteger(value) && (value as number) >= 0
        case 'number':
            return typeof value === 'number' && Number.isFinite(value)
        case 'flag':
            return typeof value === 'boolean'
        case 'pattern':
            return typeof value === 'string' && value !== ''
        case 'country':
            return typeof value === 'string' && /^[A-Z]{2}$/.test(value)
        case 'type_groups':
            return (
                Array.isArray(value)
                && value.every((name) => typeof name === 'string' && Object.hasOwn(FILE_TYPE_GROUPS, name))
                && new Set(value).size === value.length
            )
    }
}

/**
 * Every error of a schema, in the order the server meets them, so the first one is the error the server would refuse
 * the schema with. Unlike the server, it goes on past the first error, so an editor can mark every field at once.
 *
 * @param idPattern the server's field id pattern, without delimiters
 */
export function schemaErrors(schema: unknown, types: FieldTypeDescriptor[], idPattern: string): SchemaError[] {
    const fields = isObject(schema) ? schema.fields : undefined

    if (!Array.isArray(fields) || fields.length === 0) {
        return [{ code: 'fields_missing', field: null, attribute: null }]
    }

    const idRule = new RegExp(idPattern)
    const errors: SchemaError[] = []
    const seen = new Set<string>()

    fields.forEach((field: unknown, index: number) => {
        const error = (code: SchemaErrorCode, attribute: string | null = null): void => {
            errors.push({ code, field: index, attribute })
        }

        if (!isObject(field)) {
            error('field_not_object')
            return
        }

        if (typeof field.id !== 'string' || !idRule.test(field.id)) {
            error('id_invalid', 'id')
            return
        }

        const type = types.find((descriptor) => descriptor.type === field.type)

        if (type === undefined) {
            error('type_unknown', 'type')
            return
        }

        const validation = field.validation ?? {}

        if (!isObject(validation)) {
            error('validation_not_object', 'validation')
            return
        }

        if (field.required !== undefined && field.required !== null && typeof field.required !== 'boolean') {
            error('required_not_bool', 'required')
            return
        }

        let broken = false

        for (const constraint of type.constraints) {
            const value = validation[constraint.name]

            if (value !== undefined && value !== null && !acceptsConstraint(constraint.kind, value)) {
                error('constraint_invalid', `validation.${constraint.name}`)
                broken = true
            }
        }

        if (type.hasOptions && !broken) {
            broken = optionErrors(field.options).some(([code, attribute]) => {
                error(code, attribute)
                return true
            })
        }

        if (!broken && seen.has(field.id)) {
            error('id_duplicate', 'id')
        }

        seen.add(field.id)
    })

    return errors
}

function optionErrors(options: unknown): Array<[SchemaErrorCode, string]> {
    if (!Array.isArray(options) || options.length === 0) {
        return [['options_missing', 'options']]
    }

    const values = new Set<string>()

    for (const [position, option] of options.entries()) {
        const value = isObject(option) ? option.value : option

        if (typeof value !== 'string' || value === '') {
            return [['option_value_missing', `options.${position}.value`]]
        }

        if (values.has(value)) {
            return [['option_value_duplicate', `options.${position}.value`]]
        }

        values.add(value)
    }

    return []
}
