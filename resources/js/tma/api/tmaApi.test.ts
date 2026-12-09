import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@tma/composables/useTelegram', () => ({
    useTelegram: () => ({ initData: 'signed-init-data' }),
}))

import { fetchFormDefinition, submitForm } from './tmaApi'

const fetchMock = vi.fn()

function reply(status: number, body: unknown): Response {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
})

afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
})

describe('the Mini App form api', () => {
    it('sends the link token in the query of the read and the init data in the header', async () => {
        fetchMock.mockResolvedValue(reply(200, { id: 'f1', language: 'en', fields: [] }))

        await fetchFormDefinition('form 1', 'v1.a+b.c')

        const [url, options] = fetchMock.mock.calls[0] as [string, RequestInit & { headers: Record<string, string> }]

        expect(url).toBe('/tma/api/forms/form%201?token=v1.a%2Bb.c')
        expect(options.method).toBe('GET')
        expect(options.headers['X-Telegram-Init-Data']).toBe('signed-init-data')
    })

    it('sends the token in the body of the submission', async () => {
        fetchMock.mockResolvedValue(reply(200, { status: 'accepted', submission_id: 's1' }))

        await submitForm('f1', 'v1.token', { name: 'Jane' })

        const [url, options] = fetchMock.mock.calls[0] as [string, RequestInit & { headers: Record<string, string> }]

        expect(url).toBe('/tma/api/forms/f1/submit')
        expect(options.method).toBe('POST')
        expect(JSON.parse(options.body as string)).toEqual({ token: 'v1.token', answers: { name: 'Jane' } })
        expect(options.headers['X-Telegram-Init-Data']).toBe('signed-init-data')
    })

    it('throws an error that carries the status and the messages per field', async () => {
        fetchMock.mockResolvedValue(reply(422, { status: 'invalid', errors: { f_name: ['Required'] } }))

        await expect(submitForm('f1', 't', {})).rejects.toMatchObject({
            status: 422,
            body: { errors: { f_name: ['Required'] } },
        })
    })
})
