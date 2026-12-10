import type { FormAccept, FormAnswers, FormFieldSchema } from '@shared/forms/schema'

export type { FormAnswers }

/**
 * A form as the mini app's API returns it: the schema of the version the contact was sent. Its texts come already in
 * the contact's language (`FormTextLocalizer` on the server), which `language` names. The form's internal name is not
 * sent: the contact is not shown it.
 */
export interface FormDefinition {
    id: string
    /** The contact's language, chosen by the server; the mini app picks none of its own. */
    language: string
    fields: FormFieldSchema[]
    /** The MIME types each file field takes, by field id; the server's own list for the picker's hint. */
    accept?: FormAccept
    title?: string
    /** The screen's own texts by slot (`FormPageText::slot()`), in `language`; the Mini App reads them rather than keeping its own. */
    texts: Record<string, string>
}

export interface FormSubmitResponse {
    status: 'accepted'
    submission_id: string
}

/**
 * The body of a refused request: the status the server names, and the messages per field id for a 422. A refusal of
 * opening the form also carries the screen's texts, so the refusal is told in the contact's language.
 */
export interface ApiErrorBody {
    status?: string
    message?: string
    errors?: Record<string, string[]>
    language?: string
    texts?: Record<string, string>
}
