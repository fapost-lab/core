import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { submitHostedForm } from './hostedForm'

const fetchMock = vi.fn()

function reply(status: number, body: unknown = {}): Response {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

beforeEach(() => {
    vi.stubGlobal('fetch', fetchMock)
})

afterEach(() => {
    fetchMock.mockReset()
    vi.unstubAllGlobals()
})

describe('submitting a hosted form', () => {
    it('sends the token in the JSON body, never in the URL, and no cookies', async () => {
        fetchMock.mockResolvedValue(reply(200, { status: 'accepted', submission_id: 's1' }))

        await submitHostedForm('/f/submit', 'v1.a.b', { name: 'Jane' })

        const [url, options] = fetchMock.mock.calls[0] as [string, RequestInit & { headers: Record<string, string> }]

        expect(url).toBe('/f/submit')
        expect(options.method).toBe('POST')
        expect(options.credentials).toBe('omit')
        expect(options.headers.Accept).toBe('application/json')
        expect(JSON.parse(options.body as string)).toEqual({ token: 'v1.a.b', answers: { name: 'Jane' } })
    })

    it.each([
        [200, { kind: 'accepted' }],
        [404, { kind: 'closed', reason: 'not_found' }],
        [409, { kind: 'closed', reason: 'closed' }],
        [410, { kind: 'closed', reason: 'expired' }],
        [503, { kind: 'busy' }],
        [500, { kind: 'error' }],
        [403, { kind: 'error' }],
    ])('maps %i to its result', async (status, expected) => {
        fetchMock.mockResolvedValue(reply(status))

        expect(await submitHostedForm('/f/submit', 't', {})).toEqual(expected)
    })

    it('carries the messages per field of a 422', async () => {
        fetchMock.mockResolvedValue(reply(422, { status: 'invalid', errors: { f_name: ['Required'] } }))

        expect(await submitHostedForm('/f/submit', 't', {})).toEqual({ kind: 'invalid', errors: { f_name: ['Required'] } })
    })

    it('reads a 422 without a readable body as no messages', async () => {
        fetchMock.mockResolvedValue(new Response('<html>', { status: 422 }))

        expect(await submitHostedForm('/f/submit', 't', {})).toEqual({ kind: 'invalid', errors: {} })
    })

    it('treats a network failure as an error the contact can retry', async () => {
        fetchMock.mockRejectedValue(new TypeError('offline'))

        expect(await submitHostedForm('/f/submit', 't', {})).toEqual({ kind: 'error' })
    })
})
