import { describe, expect, it } from 'vitest'
import { applySaved, stateFrom, type EditorState } from './state'
import type { FormRecord } from './types'

const record: FormRecord = {
    id: 'form-1',
    name: 'Intake',
    version: 3,
    schema: { fields: [{ id: 'f_a', type: 'text', label: { en: 'Name' } }] },
}

/** The server's side of a save: the version rises when the schema changed, and the stored schema comes back normalized. */
function save(sent: EditorState, stored: FormRecord): FormRecord {
    if (sent.version !== stored.version) {
        throw new Error('stale')
    }

    const changed = JSON.stringify(sent.schema) !== JSON.stringify(stored.schema)

    return { ...stored, name: sent.name, version: changed ? stored.version + 1 : stored.version, schema: JSON.parse(JSON.stringify(sent.schema)) }
}

describe('stateFrom', () => {
    it('copies the form so editing does not touch the props', () => {
        const state = stateFrom(record, 'en')

        state.schema.fields[0].label = { en: 'Changed' }

        expect(record.schema.fields[0].label).toEqual({ en: 'Name' })
    })

    it('turns plain-string texts and options into the base language\'s, and keeps maps as they are', () => {
        const state = stateFrom({
            ...record,
            schema: { fields: [
                { id: 'f_a', type: 'text', label: 'Name', placeholder: 'Your name' },
                { id: 'f_b', type: 'select', label: { en: 'Plan', ru: 'Тариф' }, options: ['basic', { value: 'pro', label: 'Pro' }, { value: 'max', label: { en: 'Max' } }] },
            ] },
        }, 'en')

        expect(state.schema.fields[0]).toEqual({ id: 'f_a', type: 'text', label: { en: 'Name' }, placeholder: { en: 'Your name' } })
        expect(state.schema.fields[1].label).toEqual({ en: 'Plan', ru: 'Тариф' })
        expect(state.schema.fields[1].options).toEqual([
            { value: 'basic', label: { en: 'basic' } },
            { value: 'pro', label: { en: 'Pro' } },
            { value: 'max', label: { en: 'Max' } },
        ])
    })
})

describe('applySaved', () => {
    it('takes the fresh version, name and schema into the editor', () => {
        const editor = stateFrom(record, 'en')

        applySaved(editor, { ...record, name: 'Intake 2', version: 4, schema: { fields: [{ id: 'f_a', type: 'text', label: { en: 'Name' }, required: false }] } }, 'en')

        expect(editor.version).toBe(4)
        expect(editor.name).toBe('Intake 2')
        expect(editor.schema.fields[0].required).toBe(false)
    })

    it('lets two saves in a row carry the version the first one produced', () => {
        let stored = record
        const editor = stateFrom(record, 'en')

        editor.schema.fields[0].label = { en: 'First' }
        stored = save(editor, stored)
        applySaved(editor, stored, 'en')
        expect(editor.version).toBe(4)

        editor.schema.fields[0].label = { en: 'Second' }
        expect(() => { stored = save(editor, stored) }).not.toThrow()
        applySaved(editor, stored, 'en')
        expect(editor.version).toBe(5)
    })

    it('would be refused as stale without it', () => {
        let stored = record
        const editor = stateFrom(record, 'en')

        editor.schema.fields[0].label = { en: 'First' }
        stored = save(editor, stored)
        editor.schema.fields[0].label = { en: 'Second' }

        expect(() => save(editor, stored)).toThrow('stale')
    })
})
