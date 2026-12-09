// @vitest-environment happy-dom
import {beforeEach, describe, expect, it, vi} from 'vitest'
import {mount} from '@vue/test-utils'
import {createPinia, setActivePinia} from 'pinia'

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({props: {translations: {builder: {}}}}),
}))

import FormConfig from './FormConfig.vue'
import VariableStorageEditor from '@builder/components/editor/variables/VariableStorageEditor.vue'
import {useBuilderStore} from '@builder/store/builderStore'

const SIGNUP = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'
const SURVEY = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'

function mountConfig(config: Record<string, unknown>, version = 2) {
    const builder = useBuilderStore()
    builder.contentBaseLanguage = 'en'
    builder.availableForms = [
        {id: SIGNUP, name: 'Signup', version: 3, fields: [
            {id: 'email', type: 'email', label: {en: 'E-mail', uk: 'Пошта'}},
            {id: 'city', type: 'text', label: 'City'},
            {id: 'cv', type: 'file', label: 'CV'},
        ]},
        {id: SURVEY, name: 'Survey', version: 1, fields: []},
    ]

    return mount(FormConfig, {props: {node: {id: 'n1', type: 'form', version, config}, schema: {}}})
}

function lastPatch(wrapper: ReturnType<typeof mountConfig>): Record<string, unknown> {
    const events = wrapper.emitted('update:config') as Array<[Record<string, unknown>]>
    return events[events.length - 1][0]
}

describe('FormConfig', () => {
    beforeEach(() => setActivePinia(createPinia()))

    it('lists only the assistant\'s forms and writes nothing on mount', () => {
        const wrapper = mountConfig({form_id: SIGNUP})

        const options = wrapper.findAll('[data-test=form-select] option').map((o) => o.text())
        expect(options).toContain('Signup (v3)')
        expect(options).toContain('Survey (v1)')
        expect(options).toHaveLength(3)
        expect(wrapper.emitted('update:config')).toBeUndefined()
    })

    it('flags a stored form that is not one of the assistant\'s and keeps it', () => {
        const wrapper = mountConfig({form_id: 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', contact_mapping: {email: 'contact.email'}})

        expect(wrapper.find('[data-test=form-missing]').exists()).toBe(true)
        expect(wrapper.find('[data-test=profile-pick-first]').exists()).toBe(true)
        expect(wrapper.emitted('update:config')).toBeUndefined()
    })

    it('says so when the assistant has no forms', () => {
        const wrapper = mountConfig({})
        useBuilderStore().availableForms = []

        return wrapper.vm.$nextTick().then(() => {
            expect(wrapper.find('[data-test=forms-none]').exists()).toBe(true)
        })
    })

    it('resets the mapping when another form is picked', async () => {
        const wrapper = mountConfig({form_id: SIGNUP, contact_mapping: {email: 'contact.email'}})

        await wrapper.find('[data-test=form-select]').setValue(SURVEY)

        const patch = lastPatch(wrapper)
        expect(patch.form_id).toBe(SURVEY)
        expect('contact_mapping' in patch).toBe(true)
        expect(patch.contact_mapping).toBeUndefined()
    })

    it('shows a field row per form field with the label in the base language', () => {
        const wrapper = mountConfig({form_id: SIGNUP, contact_mapping: {email: 'contact.address.email'}})

        const rows = wrapper.findAll('[data-test=profile-row]')
        expect(rows).toHaveLength(2)
        expect(rows[0].text()).toContain('E-mail')
        expect(rows[0].text()).toContain('email')
        expect((rows[0].find('input').element as HTMLInputElement).value).toBe('address.email')
        expect(rows[1].text()).toContain('City')
    })

    it('does not offer a file field a profile row', () => {
        const wrapper = mountConfig({form_id: SIGNUP})

        const rows = wrapper.findAll('[data-test=profile-row]')
        expect(rows).toHaveLength(2)
        expect(rows.map((row) => row.text()).join(' ')).not.toContain('CV')
    })

    it('stores a typed profile field with the contact prefix and drops the key when cleared', async () => {
        const wrapper = mountConfig({form_id: SIGNUP, contact_mapping: {email: 'contact.email'}})
        const inputs = wrapper.findAll('[data-test=profile-target]')

        await inputs[1].setValue('address.city')
        expect(lastPatch(wrapper).contact_mapping).toEqual({email: 'contact.email', city: 'contact.address.city'})

        const both = mountConfig({form_id: SIGNUP, contact_mapping: {email: 'contact.email', city: 'contact.city'}})
        await both.findAll('[data-test=profile-target]')[0].setValue('')
        expect(lastPatch(both).contact_mapping).toEqual({city: 'contact.city'})

        const single = mountConfig({form_id: SIGNUP, contact_mapping: {email: 'contact.email'}})
        await single.findAll('[data-test=profile-target]')[0].setValue('')
        expect(lastPatch(single).contact_mapping).toBeUndefined()
    })

    it('never stores the contact prefix twice', async () => {
        const wrapper = mountConfig({form_id: SIGNUP})
        const input = wrapper.findAll('[data-test=profile-target]')[0]

        await input.setValue('contact.contact.email')
        expect(lastPatch(wrapper).contact_mapping).toEqual({email: 'contact.email'})

        await input.setValue('  contact.address.city ')
        expect(lastPatch(wrapper).contact_mapping).toEqual({email: 'contact.address.city'})

        await input.setValue('contact.')
        expect(lastPatch(wrapper).contact_mapping).toBeUndefined()
    })

    it('says that a node of the first version does not apply the mapping', () => {
        expect(mountConfig({form_id: SIGNUP}, 1).find('[data-test=profile-unapplied]').exists()).toBe(true)
        expect(mountConfig({form_id: SIGNUP}, 2).find('[data-test=profile-unapplied]').exists()).toBe(false)
    })

    it('does not double the contact prefix when it is typed in the profile field', async () => {
        const wrapper = mountConfig({form_id: SIGNUP, contact_mapping: {email: 'contact.email'}})
        const inputs = wrapper.findAll('[data-test=profile-target]')

        await inputs[1].setValue('contact.email')
        expect(lastPatch(wrapper).contact_mapping).toEqual({email: 'contact.email', city: 'contact.email'})

        await inputs[1].setValue('contact.address.city')
        expect(lastPatch(wrapper).contact_mapping).toEqual({email: 'contact.email', city: 'contact.address.city'})
    })

    it('warns about an invalid profile field', () => {
        const wrapper = mountConfig({form_id: SIGNUP, contact_mapping: {email: 'contact.a.b.c'}})

        expect(wrapper.find('[data-test=profile-invalid]').exists()).toBe(true)
    })

    it('lists a mapping of an unknown field as stale and removes it on request', async () => {
        const wrapper = mountConfig({form_id: SIGNUP, contact_mapping: {gone: 'contact.old', email: 'contact.email'}})

        expect(wrapper.findAll('[data-test=profile-stale]')).toHaveLength(1)

        await wrapper.find('[data-test=profile-stale-remove]').trigger('click')

        expect(lastPatch(wrapper).contact_mapping).toEqual({email: 'contact.email'})
    })

    it('lists a mapping of a file field as stale so the author can remove it', async () => {
        const wrapper = mountConfig({form_id: SIGNUP, contact_mapping: {cv: 'contact.cv', email: 'contact.email'}})

        expect(wrapper.findAll('[data-test=profile-stale]')).toHaveLength(1)

        await wrapper.find('[data-test=profile-stale-remove]').trigger('click')

        expect(lastPatch(wrapper).contact_mapping).toEqual({email: 'contact.email'})
    })

    it('saves the answers as a json session variable and clears it with an empty name', () => {
        const wrapper = mountConfig({form_id: SIGNUP, save_to: {name: 'signup', storage: 'session', type: 'json', group: null}})
        const editor = wrapper.findComponent(VariableStorageEditor)

        editor.vm.$emit('update:modelValue', {name: 'lead', type: 'text', storage: 'contact', group: 'g', isList: false})
        expect(lastPatch(wrapper).save_to).toEqual({name: 'lead', type: 'json', storage: 'session', group: null})

        editor.vm.$emit('update:modelValue', {name: '  ', type: 'json', storage: 'session', group: null})
        const patch = lastPatch(wrapper)
        expect('save_to' in patch).toBe(true)
        expect(patch.save_to).toBeUndefined()
    })

    it('clamps the link lifetime', async () => {
        const wrapper = mountConfig({form_id: SIGNUP, ttl_seconds: 3600})

        await wrapper.find('[data-test=form-ttl]').setValue('10')
        expect(lastPatch(wrapper).ttl_seconds).toBe(60)

        await wrapper.find('[data-test=form-ttl]').setValue('99999999')
        expect(lastPatch(wrapper).ttl_seconds).toBe(2592000)
    })

    it('shows a translated text read-only', () => {
        const wrapper = mountConfig({form_id: SIGNUP, text: {en: 'Hi', uk: 'Привіт'}, button_label: 'Open'})

        const text = wrapper.find('[data-test=form-text]')
        expect((text.element as HTMLTextAreaElement).value).toBe('Hi')
        expect(text.attributes('disabled')).toBeDefined()
        expect(wrapper.find('[data-test=form-button-label]').attributes('disabled')).toBeUndefined()
    })
})
