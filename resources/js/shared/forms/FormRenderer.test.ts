// @vitest-environment happy-dom
import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import cases from '../../../../tests/Fixtures/forms/schema-cases.json'
import FormRenderer from './FormRenderer.vue'
import type { FormFieldSchema } from './schema'

const fields = cases.valid[0].schema.fields as FormFieldSchema[]

function render(language = 'en') {
    return mount(FormRenderer, {
        props: { fields, answers: {}, language, baseLanguage: 'en', selectPlaceholder: 'Select…' },
    })
}

describe('FormRenderer', () => {
    it('draws every field type of the server', () => {
        const wrapper = render()

        expect(wrapper.find('#form-field-f_name').attributes('type')).toBe('text')
        expect(wrapper.find('#form-field-f_age').attributes('type')).toBe('number')
        expect(wrapper.find('#form-field-f_email').attributes('type')).toBe('email')
        expect(wrapper.find('#form-field-f_phone').attributes('type')).toBe('tel')
        expect(wrapper.find('#form-field-f_date').attributes('type')).toBe('date')
        expect(wrapper.find('select#form-field-f_dept').exists()).toBe(true)
        expect(wrapper.find('#form-field-f_terms').attributes('type')).toBe('checkbox')
        expect(wrapper.find('#form-field-f_name').attributes('placeholder')).toBe('Your name')
    })

    it('shows option labels in the language and answers with the value', async () => {
        const wrapper = render('ru')
        const select = wrapper.find('select#form-field-f_dept')

        expect(select.findAll('option').map((option) => option.text())).toEqual(['Select…', 'Кадры', 'Sales'])

        await select.setValue('o_hr')

        expect(wrapper.emitted('update:answers')?.[0]).toEqual([{ f_dept: 'o_hr' }])
    })

    it('answers a checkbox with a tick', async () => {
        const wrapper = render()

        await wrapper.find('#form-field-f_terms').setValue(true)

        expect(wrapper.emitted('update:answers')?.[0]).toEqual([{ f_terms: true }])
    })
})
