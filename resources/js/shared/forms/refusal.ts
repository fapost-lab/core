/**
 * Why a form cannot be answered; each reason has a title and a body in the page texts the server sends
 * (`<reason>_title`, `<reason>_body`). The server and both screens, the hosted page and the Telegram Mini App, name
 * the same reasons by the same refusal statuses (`FormSubmissionResponse`).
 */
export type ClosedReason = 'closed' | 'expired' | 'not_found' | 'forbidden' | 'incomplete'

/** The reason each refusal status names. A `422` is the Mini App's missing token; the hosted page's `422` is a form to fix. */
export const REFUSAL_REASONS: Readonly<Record<number, ClosedReason>> = {
    403: 'forbidden',
    404: 'not_found',
    409: 'closed',
    410: 'expired',
    422: 'incomplete',
}

/** What a hosted link can meet: it has no Telegram user to be someone else's, and its token is in the link. */
export const HOSTED_REASONS: readonly ClosedReason[] = ['not_found', 'closed', 'expired']

/** What a submission can be refused with as a closed form; a `422` of a submission is a form to fix, not a closed one. */
export const SUBMIT_REASONS: readonly ClosedReason[] = ['forbidden', 'not_found', 'closed', 'expired']

/** The reason a refusal status names among the `allowed` ones, or null when the status is none of them. */
export function closedReasonOf(status: number, allowed?: readonly ClosedReason[]): ClosedReason | null {
    const reason = REFUSAL_REASONS[status]

    if (!reason || (allowed && !allowed.includes(reason))) {
        return null
    }

    return reason
}
