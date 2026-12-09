import { computed, ref } from 'vue'
import type { ApiError } from '@tma/api/tmaApi'
import type { FormAnswers, FormDefinition } from '@tma/dto/types'
import { fetchFormDefinition, submitForm } from '@tma/api/tmaApi'

const CLOSED_MESSAGE = 'This form is no longer open.'

/** What the contact is told when the server refuses a request; the Mini App's own chrome stays in English. */
function messageFor(error: ApiError): string {
    switch (error.status) {
        case 403:
            return 'This form was sent to someone else.'
        case 404:
            return 'This form was not found.'
        case 409:
            return CLOSED_MESSAGE
        case 410:
            return 'This link has expired.'
        case 503:
            return 'Please try again'
        default:
            return 'Something went wrong. Please try again.'
    }
}

export function useForm(formId: string, token: string | null) {
    const definition = ref<FormDefinition | null>(null)
    const answers = ref<FormAnswers>({})
    const loading = ref(true)
    const submitting = ref(false)
    const submitted = ref(false)
    /** Why the form could not be shown: it replaces the form. */
    const loadError = ref<string | null>(null)
    /** Why a submission was refused: the form stays, so the contact can fix it or try again. */
    const submitError = ref<string | null>(null)
    /** The server's messages per field id after a 422. */
    const fieldErrors = ref<Record<string, string[]>>({})

    async function load() {
        loading.value = true
        loadError.value = null

        if (!token) {
            loadError.value = 'This link is incomplete. Open the form from the message again.'
            loading.value = false

            return
        }

        try {
            definition.value = await fetchFormDefinition(formId, token)

            const nextAnswers: FormAnswers = {}

            for (const field of definition.value.fields ?? []) {
                nextAnswers[field.id] = field.type === 'checkbox' ? false : ''
            }

            answers.value = nextAnswers
        } catch (e) {
            loadError.value = messageFor(e as ApiError)
        } finally {
            loading.value = false
        }
    }

    async function submit() {
        if (!token) {
            return
        }

        submitting.value = true
        submitError.value = null
        fieldErrors.value = {}

        try {
            await submitForm(formId, token, answers.value)
            submitted.value = true
        } catch (e) {
            const error = e as ApiError

            if (error.status === 422 && error.body?.errors) {
                fieldErrors.value = error.body.errors
                submitError.value = 'Some answers need fixing: see the messages below the form.'
            } else if (error.status === 409 || error.status === 410 || error.status === 403 || error.status === 404) {
                // The form cannot be answered any more: showing it again would only invite another refusal.
                loadError.value = messageFor(error)
            } else {
                submitError.value = messageFor(error)
            }
        } finally {
            submitting.value = false
        }
    }

    const isValid = computed(() => {
        if (!definition.value) {
            return false
        }

        return definition.value.fields
            .filter((field) => field.required)
            .every((field) => {
                const value = answers.value[field.id]

                if (field.type === 'checkbox') {
                    return value === true
                }

                return value !== '' && value !== null && value !== undefined
            })
    })

    return {
        definition,
        answers,
        loading,
        submitting,
        submitted,
        loadError,
        submitError,
        fieldErrors,
        isValid,
        load,
        submit,
    }
}
