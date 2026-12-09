import { describe, expect, it, vi } from 'vitest'

const sendUpload = vi.hoisted(() => vi.fn(async () => ({ ok: false as const, message: null })))

vi.mock('@shared/forms/upload', () => ({ sendUpload }))

import { hostedUploader } from './hostedUpload'

describe('hostedUploader', () => {
    it('sends the token in the body with the field, and no header of its own', async () => {
        const file = new File(['x'], 'a.pdf')
        const progress = vi.fn()

        await hostedUploader('/f/upload', 'v1.tok')('cv', file, progress)

        expect(sendUpload).toHaveBeenCalledWith('/f/upload', {}, { token: 'v1.tok', field: 'cv' }, file, progress)
    })
})
