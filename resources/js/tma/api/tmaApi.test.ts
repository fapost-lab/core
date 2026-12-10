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

    it('asks for a form without a token too, leaving the query out', async () => {
        fetchMock.mockResolvedValue(reply(200, { id: 'f1', language: 'en', fields: [], texts: {} }))

        await fetchFormDefinition('f1', null)

        expect((fetchMock.mock.calls[0] as [string])[0]).toBe('/tma/api/forms/f1')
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

    it('asks without a token for a link that carries none, so the refusal brings its texts', async () => {
        fetchMock.mockResolvedValue(reply(422, { message: 'x', texts: { incomplete_title: 'Неполная ссылка' } }))

        await expect(fetchFormDefinition('f1', null)).rejects.toMatchObject({
            status: 422,
            body: { texts: { incomplete_title: 'Неполная ссылка' } },
        })

        expect(fetchMock.mock.calls[0][0]).toBe('/tma/api/forms/f1')
    })

    it('keeps the language and the texts a refusal carries', async () => {
        fetchMock.mockResolvedValue(reply(403, { status: 'forbidden', language: 'ru', texts: { forbidden_title: 'Эта форма не для вас' } }))

        await expect(fetchFormDefinition('f1', 't')).rejects.toMatchObject({
            status: 403,
            body: { language: 'ru', texts: { forbidden_title: 'Эта форма не для вас' } },
        })
    })

    it('throws status 0 when no answer comes at all', async () => {
        fetchMock.mockRejectedValue(new TypeError('offline'))

        await expect(fetchFormDefinition('f1', 't')).rejects.toMatchObject({ status: 0, body: {} })
    })
})
