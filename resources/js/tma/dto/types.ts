import type { FormAnswers, FormFieldSchema } from '@shared/forms/schema'

export type { FormAnswers }

/**
 * A form as the mini app's API returns it: the schema of the version the contact was sent, with a title. Its texts
 * come already in the contact's language (`FormTextLocalizer` on the server), which `language` names.
 */
export interface FormDefinition {
    id: string
    title?: string
    /** The contact's language, chosen by the server; the mini app picks none of its own. */
    language?: string
    fields: FormFieldSchema[]
}

export interface FormSubmitResponse {
    success: boolean
    message?: string
}
