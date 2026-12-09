import type { FieldTypeDescriptor, FormSchema } from '@shared/forms/schema'

/** What `Builder\BuilderFormController::show` sends. */
export interface FormRecord {
    id: string
    name: string
    version: number
    schema: FormSchema
}

export interface FormRules {
    idPattern: string
    maxFields: number
    maxOptions: number
    maxTextLength: number
}

export interface LanguageEntry {
    code: string
    isBase: boolean
}

export interface FormEditorProps {
    form: FormRecord
    fieldTypes: FieldTypeDescriptor[]
    rules: FormRules
    languages: LanguageEntry[]
    /** The server's texts of the schema errors, by code (`forms.schema_errors`). */
    schemaErrors: Record<string, string>
    /** The staff labels of the file type groups by group name (`forms.file_type_groups`), in the order they are offered. */
    typeGroups: Record<string, string>
    readOnly: boolean
    /** What the person may do beyond editing. */
    can: { exportAnswers: boolean }
    urls: { save: string; back: string; answers: string }
}

/** `builder.forms` of the lang files. */
export interface FormsTranslations {
    title: string
    back: string
    name: string
    version: string
    save: string
    saving: string
    saved: string
    close: string
    read_only: string
    download_answers: string
    stale: string
    tabs: { fields: string; translations: string }
    fields: {
        title: string
        add: string
        empty: string
        empty_hint: string
        untitled: string
        required: string
        move_up: string
        move_down: string
        remove: string
        has_error: string
        limit: string
    }
    settings: {
        title: string
        pick: string
        type: string
        label: string
        placeholder: string
        required: string
        options: string
        option: string
        add_option: string
        remove_option: string
        options_limit: string
        type_groups_default: string
    }
    preview: { title: string; hint: string; select_placeholder: string; choose_file: string }
    translate: {
        title: string
        pick: string
        empty: string
        base: string
        progress: string
        label: string
        placeholder: string
        option: string
    }
}

export interface FormFlash {
    success?: string | null
    error?: string | null
}
