// @vitest-environment happy-dom
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const mocks = vi.hoisted(() => ({
    route: { params: { formId: 'f1' }, query: {} as Record<string, string> },
    telegram: {
        ready: vi.fn(),
        expand: vi.fn(),
        close: vi.fn(),
        showAlert: vi.fn(),
        showMainButton: vi.fn(),
        hideMainButton: vi.fn(),
    },
    api: {
        fetchFormDefinition: vi.fn(),
        submitForm: vi.fn(),
    },
}))

vi.mock('vue-router', () => ({ useRoute: () => mocks.route }))
vi.mock('@tma/composables/useTelegram', () => ({ useTelegram: () => mocks.telegram }))
vi.mock('@tma/api/tmaApi', () => mocks.api)

import FormView from './FormView.vue'

function mountView() {
    return mount(FormView, { global: { stubs: { FormRenderer: true } } })
}

beforeEach(() => {
    mocks.route.query = {}
    Object.values(mocks.telegram).forEach((spy) => spy.mockReset())
    mocks.api.fetchFormDefinition.mockReset()
    mocks.api.submitForm.mockReset()
})

describe('FormView', () => {
    it('hides the main button once, before unmount, when the submission is refused as closed', async () => {
        mocks.route.query = { token: 't1' }
        mocks.api.fetchFormDefinition.mockResolvedValue({ id: 'f1', language: 'en', fields: [] })
        mocks.api.submitForm.mockRejectedValue(Object.assign(new Error('closed'), { status: 409, body: {} }))

        const wrapper = mountView()
        await flushPromises()

        expect(mocks.telegram.showMainButton).toHaveBeenCalledTimes(1)
        expect(mocks.telegram.hideMainButton).not.toHaveBeenCalled()

        const onSubmit = mocks.telegram.showMainButton.mock.calls[0][1] as () => Promise<void>
        await onSubmit()
        await flushPromises()

        expect(mocks.telegram.hideMainButton).toHaveBeenCalledTimes(1)
        expect(mocks.telegram.close).not.toHaveBeenCalled()
        expect(wrapper.text()).toContain('This form is no longer open.')

        wrapper.unmount()
    })

    it('shows the incomplete link message and no main button when the link has no token', async () => {
        const wrapper = mountView()
        await flushPromises()

        expect(mocks.telegram.showMainButton).not.toHaveBeenCalled()
        expect(mocks.api.fetchFormDefinition).not.toHaveBeenCalled()
        expect(wrapper.text()).toContain('This link is incomplete. Open the form from the message again.')

        wrapper.unmount()
    })
})
