// @vitest-environment happy-dom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { sendUpload, uploadRefusalMessage } from './upload'

class FakeXhr {
    static last: FakeXhr
    method = ''
    url = ''
    headers: Record<string, string> = {}
    withCredentials = true
    status = 0
    responseText = ''
    body: FormData | null = null
    upload: { onprogress: ((event: ProgressEvent) => void) | null } = { onprogress: null }
    onload: (() => void) | null = null
    onerror: (() => void) | null = null
    onabort: (() => void) | null = null

    constructor() {
        FakeXhr.last = this
    }

    open(method: string, url: string): void {
        this.method = method
        this.url = url
    }

    setRequestHeader(name: string, value: string): void {
        this.headers[name] = value
    }

    send(body: FormData): void {
        this.body = body
    }
}

beforeEach(() => {
    vi.stubGlobal('XMLHttpRequest', FakeXhr)
})

afterEach(() => {
    vi.unstubAllGlobals()
})

function start(headers: Record<string, string> = {}) {
    const progress = vi.fn()
    const file = new File(['abc'], 'a.pdf', { type: 'application/pdf' })
    const result = sendUpload('/f/upload', headers, { token: 't', field: 'cv' }, file, progress)

    return { result, progress, xhr: FakeXhr.last }
}

describe('sendUpload', () => {
    it('posts the token, the field and the file as multipart, with no cookie', () => {
        const { xhr } = start({ 'X-Telegram-Init-Data': 'signed' })

        expect(xhr.method).toBe('POST')
        expect(xhr.url).toBe('/f/upload')
        expect(xhr.withCredentials).toBe(false)
        expect(xhr.headers).toMatchObject({ Accept: 'application/json', 'X-Telegram-Init-Data': 'signed' })
        expect(xhr.body?.get('token')).toBe('t')
        expect(xhr.body?.get('field')).toBe('cv')
        expect((xhr.body?.get('file') as File).name).toBe('a.pdf')
    })

    it('reports progress as a fraction and resolves a 201 with the file', async () => {
        const { result, progress, xhr } = start()

        xhr.upload.onprogress?.({ lengthComputable: true, loaded: 1, total: 4 } as ProgressEvent)
        xhr.status = 201
        xhr.responseText = JSON.stringify({ handle: 'H1', name: 'a.pdf', size: 3, mime: 'application/pdf' })
        xhr.onload?.()

        expect(progress).toHaveBeenCalledWith(0.25)
        await expect(result).resolves.toEqual({ ok: true, file: { handle: 'H1', name: 'a.pdf', size: 3, mime: 'application/pdf' } })
    })

    it('resolves a 422 with the server message, in either body shape', async () => {
        const first = start()

        first.xhr.status = 422
        first.xhr.responseText = JSON.stringify({ status: 'invalid', errors: { file: ['Not allowed.'] } })
        first.xhr.onload?.()

        await expect(first.result).resolves.toEqual({ ok: false, message: 'Not allowed.' })

        const second = start()

        second.xhr.status = 422
        second.xhr.responseText = JSON.stringify({ message: 'Too big.', errors: { file: ['The file is too big.'] } })
        second.xhr.onload?.()

        await expect(second.result).resolves.toEqual({ ok: false, message: 'The file is too big.' })
    })

    it('resolves other refusals and a lost connection without a message', async () => {
        const gone = start()

        gone.xhr.status = 410
        gone.xhr.responseText = JSON.stringify({ status: 'expired' })
        gone.xhr.onload?.()

        await expect(gone.result).resolves.toEqual({ ok: false, message: null })

        const lost = start()

        lost.xhr.onerror?.()

        await expect(lost.result).resolves.toEqual({ ok: false, message: null })
    })
})

describe('uploadRefusalMessage', () => {
    it('finds no message in a body without one', () => {
        expect(uploadRefusalMessage(null)).toBeNull()
        expect(uploadRefusalMessage({ errors: {} })).toBeNull()
        expect(uploadRefusalMessage({ message: 'Oops' })).toBe('Oops')
    })
})
