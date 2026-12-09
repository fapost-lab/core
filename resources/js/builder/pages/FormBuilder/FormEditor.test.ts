// @vitest-environment happy-dom
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { FormEditorProps, FormRecord, FormsTranslations } from './types'

/**
 * Stands in for Inertia: `usePage()` holds the shared props, and `useForm().put()` plays the server of a save. It bumps
 * the version when the schema changed, refuses a stale one, and answers with the page's new props, as the redirect to
 * the same page does. Like the real `useForm`, it never reads those props again by itself.
 */
const inertia = vi.hoisted(() => ({
    page: null as unknown as { props: Record<string, unknown> },
    sent: [] as Array<{ name: string; version: number; label: unknown }>,
    stored: null as unknown as { name: string; version: number; schema: { fields: Array<Record<string, unknown>> } },
}))

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, reactive } = await import('vue')

    inertia.page = reactive({ props: {} })

    return {
        Head: defineComponent({ render: () => null }),
        router: { on: () => () => undefined },
        usePage: () => inertia.page,
        useForm: (data: Record<string, unknown>) => {
            const form = reactive({
                ...data,
                errors: {} as Record<string, string>,
                processing: false,
                defaults: () => undefined,
                clearErrors: (...keys: string[]) => {
                    keys.length === 0 ? (form.errors = {}) : keys.forEach((key) => delete form.errors[key])
                },
                put: (_url: string, options: { onSuccess?: () => void }) => {
                    const { name, version, schema } = form as unknown as { name: string; version: number; schema: typeof inertia.stored.schema }

                    inertia.sent.push({ name, version, label: schema.fields[0].label })

                    if (version !== inertia.stored.version) {
                        form.errors = { version: 'The form was changed elsewhere.' }
                        return
                    }

                    const changed = JSON.stringify(schema) !== JSON.stringify(inertia.stored.schema)

                    inertia.stored = { name, version: changed ? version + 1 : version, schema: JSON.parse(JSON.stringify(schema)) }
                    ;(inertia.page.props as { form: unknown }).form = { id: 'form-1', ...inertia.stored }
                    options.onSuccess?.()
                },
            })

            return form
        },
    }
})

import FormEditor from './FormEditor.vue'

const strings: FormsTranslations = {
    title: 'Form', back: 'Back', name: 'Form name', version: 'Version :version', save: 'Save', saving: 'Saving…',
    saved: 'Saved', close: 'Close', read_only: 'Read only', download_answers: 'Download answers (CSV)', stale: 'Stale',
    tabs: { fields: 'Fields', translations: 'Translations' },
    fields: { title: 'Fields', add: 'Add field', empty: 'No fields', empty_hint: 'Add one', untitled: 'Untitled field', required: 'Required', move_up: 'Move up', move_down: 'Move down', remove: 'Remove field', has_error: 'Needs attention', limit: 'Limit' },
    settings: { title: 'Field settings', pick: 'Pick', type: 'Type', label: 'Label', placeholder: 'Placeholder', required: 'Required', options: 'Options', option: 'Option :n', add_option: 'Add option', remove_option: 'Remove option :n', options_limit: 'Limit', type_groups_default: 'Default groups' },
    preview: { title: 'Preview', hint: 'Not saved', select_placeholder: 'Select…', choose_file: 'Choose a file' },
    translate: { title: 'Texts', pick: 'Pick', empty: 'No texts', base: 'Base language', progress: ':filled/:total translated', label: 'Label', placeholder: 'Placeholder', option: 'Option :n' },
}

const record: FormRecord = {
    id: 'form-1',
    name: 'Intake',
    version: 3,
    schema: {
        fields: [
            { id: 'f_name', type: 'text', label: { en: 'Name', uk: 'Імʼя' }, required: true },
            { id: 'f_dept', type: 'select', label: { en: 'Department' }, options: [{ value: 'o_a', label: { en: 'Sales' } }] },
        ],
    },
}

function propsFor(languages: Array<{ code: string; isBase: boolean }>): FormEditorProps {
    return {
        form: JSON.parse(JSON.stringify(record)),
        fieldTypes: [
            { type: 'text', label: 'Text', inputType: 'text', hasOptions: false, hasPlaceholder: true, constraints: [{ name: 'min_length', kind: 'count', label: 'Minimum length' }] },
            { type: 'select', label: 'Choice', inputType: null, hasOptions: true, hasPlaceholder: true, constraints: [] },
        ],
        rules: { idPattern: '^f_[a-z0-9]{8}$|^f_name$|^f_dept$', maxFields: 50, maxOptions: 100, maxTextLength: 255 },
        languages,
        schemaErrors: { fields_missing: 'Add a field', constraint_invalid: 'Not valid here' },
        typeGroups: { images: 'Images' },
        readOnly: false,
        can: { exportAnswers: true },
        urls: { save: '/builder/forms/form-1', back: '/console/forms', answers: '/builder/forms/form-1/answers.csv' },
    }
}

function mountEditor(languages = [{ code: 'en', isBase: true }, { code: 'uk', isBase: false }]) {
    const props = propsFor(languages)

    inertia.page.props = { translations: { builder: { forms: strings } }, flash: {}, form: props.form }
    inertia.sent = []
    inertia.stored = JSON.parse(JSON.stringify(record))

    return mount(FormEditor, { props, attachTo: document.body })
}

describe('FormEditor', () => {
    beforeEach(() => {
        document.body.innerHTML = ''
    })

    it('draws the fields, the selected field settings from its descriptor, and the preview', () => {
        const wrapper = mountEditor()

        expect(wrapper.text()).toContain('Version 3')
        expect((wrapper.find('#field-label').element as HTMLInputElement).value).toBe('Name')
        expect(wrapper.find('#field-placeholder').exists()).toBe(true)
        expect(wrapper.find('#field-constraint-min_length').attributes('type')).toBe('number')
        expect(wrapper.find('#preview-f_name').exists()).toBe(true)
    })

    it('offers the answers download as a plain link, only when the person may export', async () => {
        const wrapper = mountEditor()
        const link = wrapper.find('a[download]')

        expect(link.attributes('href')).toBe('/builder/forms/form-1/answers.csv')
        expect(link.text()).toContain('Download answers (CSV)')

        await wrapper.setProps({ can: { exportAnswers: false } })

        expect(wrapper.find('a[download]').exists()).toBe(false)
    })

    it('shows the Translations tab only when the tenant has more than one language', () => {
        expect(mountEditor().text()).toContain('Translations')
        expect(mountEditor([{ code: 'en', isBase: true }]).text()).not.toContain('Translations')
    })

    it('edits the base language and keeps the other languages of the text', async () => {
        const wrapper = mountEditor()

        await wrapper.find('#field-label').setValue('Full name')
        await wrapper.findAll('button').find((button) => button.text() === 'Save')?.trigger('click')

        expect(inertia.sent[0].label).toEqual({ en: 'Full name', uk: 'Імʼя' })
    })

    it('carries the new version into the second save in a row', async () => {
        const wrapper = mountEditor()
        const save = async () => wrapper.findAll('button').find((button) => button.text() === 'Save')?.trigger('click')

        await wrapper.find('#field-label').setValue('First')
        await save()
        await flushPromises()
        expect(wrapper.text()).toContain('Version 4')

        await wrapper.find('#field-label').setValue('Second')
        await save()
        await flushPromises()

        expect(inertia.sent.map((sent) => sent.version)).toEqual([3, 4])
        expect(wrapper.text()).toContain('Version 5')
        expect(wrapper.text()).not.toContain('The form was changed elsewhere.')
    })

    it('sends a constraint as a number, and removes it when the input is emptied', async () => {
        const wrapper = mountEditor()
        const input = wrapper.find('#field-constraint-min_length')
        const save = async () => wrapper.findAll('button').find((button) => button.text() === 'Save')?.trigger('click')

        await input.setValue('4')
        await save()
        expect(inertia.stored.schema.fields[0].validation).toEqual({ min_length: 4 })

        await input.setValue('')
        await save()
        expect(inertia.stored.schema.fields[0]).not.toHaveProperty('validation')
    })

    it('edits a translation on its tab and saves it with the form', async () => {
        const wrapper = mountEditor()

        await wrapper.findAll('[role="tab"]').find((tab) => tab.text() === 'Translations')?.trigger('mousedown', { button: 0 })
        await wrapper.find('#translation-uk').setValue('Повне імʼя')

        // The tab's preview shows the form in the translated language.
        expect(wrapper.find('label[for="translation-preview-f_name"]').text()).toContain('Повне імʼя')

        await wrapper.findAll('button').find((button) => button.text() === 'Save')?.trigger('click')

        expect(inertia.sent[0].label).toEqual({ en: 'Name', uk: 'Повне імʼя' })
    })
})
