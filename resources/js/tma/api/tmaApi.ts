import type { ApiErrorBody, FormAnswers, FormDefinition, FormSubmitResponse } from '@tma/dto/types'
import { useTelegram } from '@tma/composables/useTelegram'

const BASE = '/tma/api'

/** A refused request: the HTTP status (0 when no answer came at all) and the body the server answered with (`errors` for a 422). */
export interface ApiError extends Error {
    status: number
    body: ApiErrorBody
}

async function request<T>(method: string, url: string, body: unknown = null): Promise<T> {
    const { initData } = useTelegram()

    const options: RequestInit & { headers: Record<string, string> } = {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Telegram-Init-Data': initData,
        },
    }

    if (body) {
        options.body = JSON.stringify(body)
    }

    let response: Response

    try {
        response = await fetch(`${BASE}${url}`, options)
    } catch {
        throw Object.assign(new Error('Request failed'), { status: 0, body: {} }) as ApiError
    }

    if (!response.ok) {
        const parsed = await response.json().catch(() => ({})) as ApiErrorBody
        const error = Object.assign(new Error(parsed.message ?? parsed.status ?? `HTTP ${response.status}`), {
            status: response.status,
            body: parsed,
        }) as ApiError

        throw error
    }

    return response.json() as Promise<T>
}

/**
 * The form of the link `token` names, as the contact's session was sent it. A link without a token is asked all the same:
 * the server refuses it with the screen's texts, which is the only way the Mini App can tell the contact in their language.
 */
export const fetchFormDefinition = (formId: string, token: string | null): Promise<FormDefinition> =>
    request<FormDefinition>('GET', `/forms/${encodeURIComponent(formId)}${token === null ? '' : `?token=${encodeURIComponent(token)}`}`)

export const submitForm = (formId: string, token: string, answers: FormAnswers): Promise<FormSubmitResponse> =>
    request<FormSubmitResponse>('POST', `/forms/${encodeURIComponent(formId)}/submit`, { token, answers })
