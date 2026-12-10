// @vitest-environment happy-dom
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

vi.mock('./hostedForm', async (importOriginal) => ({
    ...(await importOriginal<typeof import('./hostedForm')>()),
    submitHostedForm: vi.fn(),
}))

import HostedFormPage from './HostedFormPage.vue'
import { submitHostedForm, type HostedFormPayload } from './hostedForm'

const submitMock = vi.mocked(submitHostedForm)

const payload: HostedFormPayload = {
    token: 'v1.a.b',
    submitUrl: '/f/submit',
    uploadUrl: '/f/upload',
    language: 'en',
    fields: [{ id: 'f_name', type: 'text', label: 'Name', required: true }],
    accept: {},
    texts: {
        title: 'Sign up',
        submit: 'Send',
        sending: 'Sending…',
        select_placeholder: 'Choose…',
        required_missing: 'Fill in the required fields.',
        fix_answers: 'Some answers need fixing:',
        busy: 'Busy, try again.',
        error: 'Something went wrong.',
        submitted_title: 'Thank you!',
        submitted_body: 'Sent.',
        closed_title: 'Closed',
        closed_body: 'Closed body.',
        expired_title: 'Expired',
        expired_body: 'Expired body.',
        not_found_title: 'Not found',
        not_found_body: 'Not found body.',
    },
}

async function mountPage(answer?: string) {
    const wrapper = mount(HostedFormPage, { props: { payload } })

    if (answer !== undefined) {
        await wrapper.find('#form-field-f_name').setValue(answer)
    }

    return wrapper
}

beforeEach(() => {
    submitMock.mockReset()
})

describe('the hosted form page', () => {
    it('names the form for assistive technology', async () => {
        const wrapper = await mountPage()

        expect(wrapper.find('form').attributes('aria-label')).toBe('Sign up')
    })

    it('checks the required fields before any request', async () => {
        const wrapper = await mountPage()

        await wrapper.find('form').trigger('submit')

        expect(submitMock).not.toHaveBeenCalled()
        expect(wrapper.find('[role="alert"]').text()).toBe('Fill in the required fields.')
    })

    it('disables the button and says so while the answers are sent, and ignores a second press', async () => {
        let finish: (value: { kind: 'accepted' }) => void = () => undefined
        submitMock.mockReturnValue(new Promise((resolve) => { finish = resolve }))
        const wrapper = await mountPage('Jane')

        await wrapper.find('form').trigger('submit')

        const button = wrapper.find('button[type="submit"]')
        expect(button.attributes('disabled')).toBeDefined()
        expect(button.text()).toBe('Sending…')

        await wrapper.find('form').trigger('submit')
        expect(submitMock).toHaveBeenCalledTimes(1)
        expect(submitMock).toHaveBeenCalledWith('/f/submit', 'v1.a.b', { f_name: 'Jane' })

        finish({ kind: 'accepted' })
        await flushPromises()

        expect(wrapper.text()).toContain('Thank you!')
        expect(wrapper.find('form').exists()).toBe(false)
    })

    it.each([
        ['closed', 'Closed body.'],
        ['expired', 'Expired body.'],
        ['not_found', 'Not found body.'],
    ] as const)('swaps the form for the %s message', async (reason, body) => {
        submitMock.mockResolvedValue({ kind: 'closed', reason })
        const wrapper = await mountPage('Jane')

        await wrapper.find('form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('form').exists()).toBe(false)
        expect(wrapper.text()).toContain(body)
    })

    it('shows the busy text and keeps the form so the same answers can be sent again', async () => {
        submitMock.mockResolvedValue({ kind: 'busy' })
        const wrapper = await mountPage('Jane')

        await wrapper.find('form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[role="alert"]').text()).toBe('Busy, try again.')
        expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeUndefined()
    })

    it('lists the server messages per field under the field label', async () => {
        submitMock.mockResolvedValue({ kind: 'invalid', errors: { f_name: ['Too short.'] } })
        const wrapper = await mountPage('J')

        await wrapper.find('form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[role="alert"]').text()).toContain('Some answers need fixing:')
        expect(wrapper.find('[role="alert"] li').text()).toBe('Name: Too short.')
    })

    it('shows the error text for a refusal with no readable field errors', async () => {
        submitMock.mockResolvedValue({ kind: 'invalid', errors: {} })
        const wrapper = await mountPage('Jane')

        await wrapper.find('form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[role="alert"]').text()).toBe('Something went wrong.')
    })
})
