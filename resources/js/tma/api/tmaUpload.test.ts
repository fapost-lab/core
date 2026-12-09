import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@tma/composables/useTelegram', () => ({
    useTelegram: () => ({ initData: 'signed-init-data' }),
}))

const sendUpload = vi.hoisted(() => vi.fn(async () => ({ ok: false as const, message: null })))

vi.mock('@shared/forms/upload', () => ({ sendUpload }))

import { tmaUploader } from './tmaUpload'

describe('tmaUploader', () => {
    beforeEach(() => {
        sendUpload.mockClear()
    })

    it('posts to the form\'s upload route with the init data header and the link token', async () => {
        const file = new File(['x'], 'a.pdf')
        const progress = vi.fn()

        await tmaUploader('form 1', 'v1.tok')('cv', file, progress)

        expect(sendUpload).toHaveBeenCalledWith(
            '/tma/api/forms/form%201/upload',
            { 'X-Telegram-Init-Data': 'signed-init-data' },
            { token: 'v1.tok', field: 'cv' },
            file,
            progress,
        )
    })
})
