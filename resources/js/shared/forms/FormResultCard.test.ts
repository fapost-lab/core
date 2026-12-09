// @vitest-environment happy-dom
import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import FormResultCard from './FormResultCard.vue'

describe('FormResultCard', () => {
    it('is a status and takes the focus to its heading when it replaces the form', () => {
        const wrapper = mount(FormResultCard, { props: { title: 'Thank you', body: 'Sent' }, attachTo: document.body })

        expect(wrapper.attributes('role')).toBe('status')
        expect(document.activeElement).toBe(wrapper.find('h1').element)
        expect(wrapper.find('h1').attributes('tabindex')).toBe('-1')

        wrapper.unmount()
    })
})
