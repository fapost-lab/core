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
        const state = stateFrom(record)

        state.schema.fields[0].label = { en: 'Changed' }

        expect(record.schema.fields[0].label).toEqual({ en: 'Name' })
    })
})

describe('applySaved', () => {
    it('takes the fresh version, name and schema into the editor', () => {
        const editor = stateFrom(record)

        applySaved(editor, { ...record, name: 'Intake 2', version: 4, schema: { fields: [{ id: 'f_a', type: 'text', label: { en: 'Name' }, required: false }] } })

        expect(editor.version).toBe(4)
        expect(editor.name).toBe('Intake 2')
        expect(editor.schema.fields[0].required).toBe(false)
    })

    it('lets two saves in a row carry the version the first one produced', () => {
        let stored = record
        const editor = stateFrom(record)

        editor.schema.fields[0].label = { en: 'First' }
        stored = save(editor, stored)
        applySaved(editor, stored)
        expect(editor.version).toBe(4)

        editor.schema.fields[0].label = { en: 'Second' }
        expect(() => { stored = save(editor, stored) }).not.toThrow()
        applySaved(editor, stored)
        expect(editor.version).toBe(5)
    })

    it('would be refused as stale without it', () => {
        let stored = record
        const editor = stateFrom(record)

        editor.schema.fields[0].label = { en: 'First' }
        stored = save(editor, stored)
        editor.schema.fields[0].label = { en: 'Second' }

        expect(() => save(editor, stored)).toThrow('stale')
    })
})
