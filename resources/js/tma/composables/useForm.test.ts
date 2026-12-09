import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({
    fetchFormDefinition: vi.fn(),
    submitForm: vi.fn(),
}))

vi.mock('@tma/api/tmaApi', () => api)

import { useForm } from './useForm'

function apiError(status: number, body: Record<string, unknown> = {}) {
    return Object.assign(new Error('refused'), { status, body })
}

async function loadedForm() {
    api.fetchFormDefinition.mockResolvedValue({ id: 'f1', language: 'en', fields: [] })

    const form = useForm('f1', 'v1.token')
    await form.load()

    return form
}

beforeEach(() => {
    api.fetchFormDefinition.mockReset()
    api.submitForm.mockReset()
})

describe('useForm', () => {
    it('reports an incomplete link without calling the server when there is no token', async () => {
        const form = useForm('f1', null)

        await form.load()

        expect(form.loadError.value).toBe('This link is incomplete. Open the form from the message again.')
        expect(form.loading.value).toBe(false)
        expect(api.fetchFormDefinition).not.toHaveBeenCalled()
    })

    it('keeps the form and shows the messages per field after a 422', async () => {
        const form = await loadedForm()
        api.submitForm.mockRejectedValue(apiError(422, { errors: { email: ['Invalid e-mail.'] } }))

        await form.submit()

        expect(form.fieldErrors.value).toEqual({ email: ['Invalid e-mail.'] })
        expect(form.submitError.value).toBe('Some answers need fixing: see the messages below the form.')
        expect(form.loadError.value).toBeNull()
        expect(form.submitted.value).toBe(false)
    })

    it.each([
        [403, 'This form was sent to someone else.'],
        [404, 'This form was not found.'],
        [409, 'This form is no longer open.'],
        [410, 'This link has expired.'],
    ])('replaces the form when the server answers %i', async (status, message) => {
        const form = await loadedForm()
        api.submitForm.mockRejectedValue(apiError(status))

        await form.submit()

        expect(form.loadError.value).toBe(message)
        expect(form.submitError.value).toBeNull()
        expect(form.submitted.value).toBe(false)
    })

    it('keeps the form for a retry when the server is unavailable', async () => {
        const form = await loadedForm()
        api.submitForm.mockRejectedValue(apiError(503))

        await form.submit()

        expect(form.submitError.value).toBe('Please try again')
        expect(form.loadError.value).toBeNull()
    })
})
