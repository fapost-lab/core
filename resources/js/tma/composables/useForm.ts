import { computed, ref } from 'vue'
import type { ApiError } from '@tma/api/tmaApi'
import type { FormAnswers, FormDefinition } from '@tma/dto/types'
import { fetchFormDefinition, submitForm } from '@tma/api/tmaApi'
import { initialAnswers, requiredAnswered } from '@shared/forms/answers'
import { closedReasonOf, SUBMIT_REASONS, type ClosedReason } from '@shared/forms/refusal'

export type { ClosedReason }

/**
 * The retry button's name when the server's texts never arrived (no network, a throttle). With the 401/429 notices
 * below, it is all the words the Mini App has of its own; it is a label for screen readers alone, picked by the
 * language Telegram reports for the user.
 */
const RETRY_LABELS: Record<string, string> = { en: 'Try again', ru: 'Повторить', uk: 'Спробувати ще раз' }

/** A refused sign-in (401): only reopening the form from the chat helps. Too many attempts (429): wait, then retry. */
export type Notice = 'reopen' | 'throttled'

const NOTICES: Record<Notice, Record<string, string>> = {
    reopen: { en: 'Reopen the form from the chat', ru: 'Откройте форму заново из чата', uk: 'Відкрийте форму заново з чату' },
    throttled: { en: 'Too many attempts, try again in a minute', ru: 'Слишком много попыток, попробуйте через минуту', uk: 'Забагато спроб, спробуйте за хвилину' },
}

function pick(labels: Record<string, string>, languageCode: string | null | undefined): string {
    return labels[(languageCode ?? '').slice(0, 2).toLowerCase()] ?? labels.en
}

export function retryLabel(languageCode: string | null | undefined): string {
    return pick(RETRY_LABELS, languageCode)
}

/**
 * The form screen's state. Apart from the retry label and the 401/429 notices (client constants by Telegram's language),
 * every text it shows is in `texts`, which the server sends in the contact's language with the form or with its
 * refusal. Until the first answer there are none, so the screen shows a spinner, and when no answer carries them (no
 * network, a throttle) it shows a state that needs none, or the constant notice.
 */
export function useForm(formId: string, token: string | null, languageCode: string | null = null) {
    const definition = ref<FormDefinition | null>(null)
    const answers = ref<FormAnswers>({})
    const texts = ref<Record<string, string>>({})
    const loading = ref(true)
    const submitting = ref(false)
    const submitted = ref(false)
    /** Why the form cannot be answered: it replaces the form. */
    const closedReason = ref<ClosedReason | null>(null)
    /** The form could not be asked for at all, or the answer carried no texts: only a retry is offered, named by the constant label (and told why by the notice on a 429). */
    const unavailable = ref(false)
    /** A refusal no server text covers (401, 429): said in the constant labels above, by the language Telegram reports. */
    const notice = ref<Notice | null>(null)
    const noticeText = computed(() => (notice.value === null ? '' : pick(NOTICES[notice.value], languageCode)))
    /** Which refusal of a submission the contact sees above the button; the form stays, so they can fix it or try again. */
    const submitFailure = ref<'fix_answers' | 'busy' | 'error' | null>(null)
    /** The server's messages per field id after a 422. */
    const fieldErrors = ref<Record<string, string[]>>({})

    const text = (slot: string): string => texts.value[slot] ?? ''

    /** The accessible name of the retry button: the server's `error` text when there is one, else the constant above. */
    const retryButtonLabel = computed(() => text('error') || retryLabel(languageCode))

    async function load() {
        loading.value = true
        closedReason.value = null
        unavailable.value = false
        notice.value = null

        try {
            definition.value = await fetchFormDefinition(formId, token)
            texts.value = definition.value.texts ?? {}
            answers.value = initialAnswers(definition.value.fields ?? [])
        } catch (e) {
            const error = e as ApiError
            const reason = closedReasonOf(error.status)

            if (reason && error.body?.texts) {
                texts.value = error.body.texts
                closedReason.value = reason
            } else if (error.status === 401) {
                notice.value = 'reopen'
            } else if (error.status === 429) {
                notice.value = 'throttled'
                unavailable.value = true
            } else {
                unavailable.value = true
            }
        } finally {
            loading.value = false
        }
    }

    async function submit() {
        if (!token) {
            return
        }

        submitting.value = true
        submitFailure.value = null
        fieldErrors.value = {}
        notice.value = null

        try {
            await submitForm(formId, token, answers.value)
            submitted.value = true
        } catch (e) {
            const error = e as ApiError
            const reason = closedReasonOf(error.status, SUBMIT_REASONS)

            if (error.status === 422 && error.body?.errors) {
                fieldErrors.value = error.body.errors
                submitFailure.value = 'fix_answers'
            } else if (error.status === 401 || error.status === 429) {
                notice.value = error.status === 401 ? 'reopen' : 'throttled'
            } else if (reason) {
                // The form cannot be answered any more: showing it again would only invite another refusal.
                closedReason.value = reason
            } else {
                submitFailure.value = error.status === 503 ? 'busy' : 'error'
            }
        } finally {
            submitting.value = false
        }
    }

    const isValid = computed(() => definition.value !== null && requiredAnswered(definition.value.fields, answers.value))

    return {
        definition,
        answers,
        texts,
        text,
        loading,
        submitting,
        submitted,
        closedReason,
        unavailable,
        retryButtonLabel,
        notice,
        noticeText,
        submitFailure,
        fieldErrors,
        isValid,
        load,
        submit,
    }
}
