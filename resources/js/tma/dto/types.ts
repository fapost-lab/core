import type { FormAnswers, FormFieldSchema } from '@shared/forms/schema'

export type { FormAnswers }

/** A form as the mini app's API returns it: the schema of the version the contact was sent, with a title. */
export interface FormDefinition {
    id: string
    title?: string
    fields: FormFieldSchema[]
}

export interface FormSubmitResponse {
    success: boolean
    message?: string
}
