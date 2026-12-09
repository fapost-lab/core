// @vitest-environment happy-dom
import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import FieldSettings from './FieldSettings.vue'
import type { FieldTypeDescriptor, FormFieldSchema } from '@shared/forms/schema'
import type { FormsTranslations } from './types'

const fileType: FieldTypeDescriptor = {
    type: 'file',
    label: 'File',
    inputType: null,
    hasOptions: false,
    hasPlaceholder: false,
    constraints: [
        { name: 'max_files', kind: 'count', label: 'Maximum files' },
        { name: 'max_size_mb', kind: 'count', label: 'Maximum file size (MB)' },
        { name: 'accept', kind: 'type_groups', label: 'Accepted file types' },
    ],
}

const t = {
    settings: { title: 'Field settings', type: 'Type', label: 'Label', placeholder: 'Placeholder', required: 'Required', type_groups_default: 'Default groups' },
} as unknown as FormsTranslations

function mountSettings(field: FormFieldSchema) {
    return mount(FieldSettings, {
        props: {
            field,
            index: 0,
            fieldTypes: [fileType],
            issues: [],
            base: 'en',
            rules: { idPattern: '.*', maxFields: 50, maxOptions: 100, maxTextLength: 255 },
            typeGroups: { images: 'Images', documents: 'Documents', audio: 'Audio', video: 'Video' },
            disabled: false,
            t,
        },
        attachTo: document.body,
    })
}

describe('FieldSettings for a file field', () => {
    it('draws the limits as number inputs and one checkbox per file type group', () => {
        const wrapper = mountSettings({ id: 'cv', type: 'file', label: 'CV', validation: { accept: ['audio'] } })

        expect(wrapper.find('#field-constraint-max_files').attributes('type')).toBe('number')
        expect(wrapper.find('#field-constraint-max_size_mb').attributes('type')).toBe('number')
        expect(wrapper.text()).toContain('Accepted file types')
        expect(wrapper.text()).toContain('Images')
        expect(wrapper.text()).toContain('Video')
        expect(wrapper.find('#field-constraint-accept-audio').attributes('aria-checked')).toBe('true')
        expect(wrapper.find('#field-constraint-accept-images').attributes('aria-checked')).toBe('false')
    })

    it('stores the ticked groups in the order offered, and drops the constraint when none is left', async () => {
        const wrapper = mountSettings({ id: 'cv', type: 'file', label: 'CV', validation: { accept: ['audio'] } })

        await wrapper.find('#field-constraint-accept-images').trigger('click')

        const emitted = wrapper.emitted('update:field') as Array<[FormFieldSchema]>

        expect(emitted.at(-1)?.[0].validation).toEqual({ accept: ['images', 'audio'] })

        await wrapper.setProps({ field: { id: 'cv', type: 'file', label: 'CV', validation: { accept: ['audio'] } } })
        await wrapper.find('#field-constraint-accept-audio').trigger('click')

        expect('validation' in (emitted.at(-1)?.[0] ?? {})).toBe(false)
    })
})
