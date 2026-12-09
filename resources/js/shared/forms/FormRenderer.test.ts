// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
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

describe('FormRenderer file fields', () => {
    const fileFields: FormFieldSchema[] = [
        { id: 'cv', type: 'file', label: 'CV', required: true, validation: { max_files: 1, max_size_mb: 2, accept: ['documents'] } },
    ]

    it('draws a file field with its limits and no picker when there is no uploader', () => {
        const wrapper = mount(FormRenderer, { props: { fields: fileFields, answers: { cv: [] }, language: 'en', baseLanguage: 'en', texts: { upload_choose: 'Choose a file' } } })
        const input = wrapper.find('input#form-field-cv')

        expect(input.attributes('type')).toBe('file')
        expect(input.attributes('accept')).toContain('application/pdf')
        expect(input.attributes('accept')).not.toContain('image/')
        expect(input.attributes('multiple')).toBeUndefined()
        expect(input.attributes('disabled')).toBeDefined()
        expect(wrapper.text()).toContain('Choose a file')
    })

    it('answers with the uploaded handles and says when an upload is running', async () => {
        let finish: (value: { ok: true; file: { handle: string; name: string; size: number; mime: string } }) => void = () => undefined
        const uploader = vi.fn(() => new Promise<{ ok: true; file: { handle: string; name: string; size: number; mime: string } }>((resolve) => { finish = resolve }))
        const wrapper = mount(FormRenderer, { props: { fields: fileFields, answers: { cv: [] }, language: 'en', baseLanguage: 'en', uploader } })
        const input = wrapper.find('input#form-field-cv')

        Object.defineProperty(input.element, 'files', { value: [new File(['x'], 'cv.pdf', { type: 'application/pdf' })], configurable: true })
        await input.trigger('change')

        expect(uploader).toHaveBeenCalledWith('cv', expect.any(File), expect.any(Function))
        expect(wrapper.emitted('update:busy')?.[0]).toEqual([true])

        finish({ ok: true, file: { handle: 'H1', name: 'cv.pdf', size: 1, mime: 'application/pdf' } })
        await flushPromises()

        expect(wrapper.emitted('update:answers')?.at(-1)).toEqual([{ cv: ['H1'] }])
        expect(wrapper.emitted('update:busy')?.at(-1)).toEqual([false])
    })
})
