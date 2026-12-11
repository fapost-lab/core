// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h, reactive } from 'vue'

type VisitOptions = { onSuccess?: () => void }

const { inertia } = vi.hoisted(() => ({
    inertia: {
        page: { props: {} as Record<string, unknown>, flash: {} as Record<string, unknown> },
        // What the next post answers: true runs onSuccess, false leaves the page as a validation error would.
        succeeds: true,
        posted: [] as string[],
    },
}))

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => inertia.page,
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            errors: {} as Record<string, string>,
            processing: false,
            post(url: string, options: VisitOptions = {}) {
                inertia.posted.push(url)

                if (inertia.succeeds) {
                    inertia.page.flash = { success: 'If an account with this email exists, we have sent a link.' }
                    options.onSuccess?.()
                }
            },
        }),
    Head: defineComponent({ render: () => null }),
    Link: defineComponent({
        props: { href: { type: String, required: true } },
        setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()),
    }),
}))

import ForgotPassword from './ForgotPassword.vue'

function mountPage(succeeds = true) {
    inertia.succeeds = succeeds
    inertia.posted = []
    inertia.page.flash = {}
    inertia.page.props = {
        translations: {
            auth: {
                password_reset: {
                    request: {
                        title: 'Reset password',
                        heading: 'Forgot your password?',
                        description: 'Enter your email.',
                        email: 'Email address',
                        submit: 'Send the link',
                        back: 'Back to sign in',
                        sent_heading: 'Check your email',
                        sent_hint: 'No email? Check the spam folder.',
                        resend: 'Send the link again',
                    },
                    sent: 'If an account with this email exists, we have sent a link.',
                },
            },
        },
    }

    return mount(ForgotPassword, { props: { action: '/password/email', loginUrl: '/login' } })
}

describe('the forgot password page', () => {
    it('replaces the form with a check-your-email state once the link was requested', async () => {
        const wrapper = mountPage()

        await wrapper.find('#email').setValue('someone@example.com')
        await wrapper.find('form').trigger('submit')

        expect(inertia.posted).toEqual(['/password/email'])
        expect(wrapper.find('#email').exists()).toBe(false)
        expect(wrapper.find('button[type="submit"]').exists()).toBe(false)
        expect(wrapper.text()).toContain('Check your email')
        expect(wrapper.find('[role="status"]').text()).toBe('If an account with this email exists, we have sent a link.')
        expect(wrapper.find('a[href="/login"]').text()).toBe('Back to sign in')
    })

    it('brings the form back with the address kept when the link is sent again', async () => {
        const wrapper = mountPage()

        await wrapper.find('#email').setValue('someone@example.com')
        await wrapper.find('form').trigger('submit')
        await wrapper.find('button').trigger('click')

        expect(wrapper.find('form').exists()).toBe(true)
        expect((wrapper.find('#email').element as HTMLInputElement).value).toBe('someone@example.com')
    })

    it('keeps the form when the request is refused', async () => {
        const wrapper = mountPage(false)

        await wrapper.find('#email').setValue('someone@example.com')
        await wrapper.find('form').trigger('submit')

        expect(wrapper.find('#email').exists()).toBe(true)
        expect(wrapper.text()).not.toContain('Check your email')
    })
})
