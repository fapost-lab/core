import type { FormAccept, FormAnswers, FormFieldSchema } from '@shared/forms/schema'
import { closedReasonOf, HOSTED_REASONS, type ClosedReason } from '@shared/forms/refusal'

/** What became of a submission, by what the server answered (`FormSubmissionResponse`). */
export type HostedFormResult =
    | { kind: 'accepted' }
    /** `422`: nothing was taken and the link is still usable; the messages are per field id. */
    | { kind: 'invalid'; errors: Record<string, string[]> }
    /** `404`, `409`, `410`: the form cannot be answered any more. */
    | { kind: 'closed'; reason: ClosedReason }
    /** `503`: the session was busy; sending the same answers again is safe. */
    | { kind: 'busy' }
    | { kind: 'error' }

/** What the server puts in the page for the script (`hosted.blade.php`). */
export interface HostedFormPayload {
    token: string
    submitUrl: string
    /** Where the files of file fields are sent first (`forms.hosted.upload`). */
    uploadUrl: string
    language: string
    fields: FormFieldSchema[]
    /** The MIME types each file field takes, by field id. */
    accept: FormAccept
    /** The page's texts by slot (`FormPageText::slot()`), already in the contact's language. */
    texts: Record<string, string>
}

/**
 * Sends the answers of a hosted form. The link's token travels in the body, never in the URL, and no cookie is sent
 * or kept: the token is the request's only credential.
 */
export async function submitHostedForm(submitUrl: string, token: string, answers: FormAnswers): Promise<HostedFormResult> {
    let response: Response

    try {
        response = await fetch(submitUrl, {
            method: 'POST',
            credentials: 'omit',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ token, answers }),
        })
    } catch {
        return { kind: 'error' }
    }

    if (response.status === 200) {
        return { kind: 'accepted' }
    }

    const reason = closedReasonOf(response.status, HOSTED_REASONS)

    if (reason) {
        return { kind: 'closed', reason }
    }

    if (response.status === 422) {
        return { kind: 'invalid', errors: await fieldErrors(response) }
    }

    return response.status === 503 ? { kind: 'busy' } : { kind: 'error' }
}

async function fieldErrors(response: Response): Promise<Record<string, string[]>> {
    try {
        const body = (await response.json()) as { errors?: Record<string, string[]> }

        return body.errors ?? {}
    } catch {
        return {}
    }
}
