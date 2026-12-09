import { describe, expect, it } from 'vitest'
import type { FieldTypeDescriptor, FormFieldSchema, FormSchema } from '@shared/forms/schema'
import {
    addField,
    addOption,
    changeType,
    constraintFromInput,
    toggleTypeGroup,
    fill,
    moveField,
    newFieldId,
    newOptionValue,
    removeField,
    removeOption,
    setBaseText,
    setConstraint,
    setFieldText,
    setOptionLabel,
} from './editor'

const text: FieldTypeDescriptor = {
    type: 'text',
    inputType: 'text',
    hasOptions: false,
    hasPlaceholder: true,
    constraints: [{ name: 'min_length', kind: 'count' }],
}

const choice: FieldTypeDescriptor = { type: 'choice', inputType: null, hasOptions: true, hasPlaceholder: true, constraints: [] }

function schemaOf(...ids: string[]): FormSchema {
    return { fields: ids.map((id) => ({ id, type: 'text', label: { en: id } })) }
}

describe('generated ids', () => {
    it('builds a field id and an option value of eight lowercase characters', () => {
        expect(newFieldId([])).toMatch(/^f_[a-z0-9]{8}$/)
        expect(newOptionValue([])).toMatch(/^o_[a-z0-9]{8}$/)
    })

    it('is unique among existing ids, also when the first draws collide', () => {
        const seen = new Set<string>()

        for (let round = 0; round < 200; round++) {
            const id = newFieldId(seen)

            expect(seen.has(id)).toBe(false)
            seen.add(id)
        }
    })
})

describe('addField', () => {
    it('appends a field of the type with an empty base label and returns its id to select', () => {
        const added = addField(schemaOf('f_a'), text, 'en')

        expect(added.schema.fields).toHaveLength(2)
        expect(added.schema.fields[1]).toMatchObject({ id: added.id, type: 'text', label: { en: '' }, required: false })
        expect(added.schema.fields[1].options).toBeUndefined()
    })

    it('gives a type with options one empty option', () => {
        const field = addField({ fields: [] }, choice, 'en').schema.fields[0]

        expect(field.options).toHaveLength(1)
        expect(field.options?.[0]).toMatchObject({ value: expect.stringMatching(/^o_[a-z0-9]{8}$/), label: { en: '' } })
    })

    it('leaves the schema it was given as it was', () => {
        const schema = schemaOf('f_a')

        addField(schema, text, 'en')

        expect(schema.fields).toHaveLength(1)
    })
})

describe('removeField and moveField', () => {
    it('removes the field at the position', () => {
        expect(removeField(schemaOf('a', 'b', 'c'), 1).fields.map((field) => field.id)).toEqual(['a', 'c'])
    })

    it('moves a field one step either way', () => {
        expect(moveField(schemaOf('a', 'b', 'c'), 1, -1).fields.map((field) => field.id)).toEqual(['b', 'a', 'c'])
        expect(moveField(schemaOf('a', 'b', 'c'), 1, 1).fields.map((field) => field.id)).toEqual(['a', 'c', 'b'])
    })

    it('does not move past either end', () => {
        const schema = schemaOf('a', 'b')

        expect(moveField(schema, 0, -1)).toBe(schema)
        expect(moveField(schema, 1, 1)).toBe(schema)
    })
})

describe('changeType', () => {
    const field: FormFieldSchema = {
        id: 'f_a',
        type: 'text',
        label: { en: 'Name' },
        required: true,
        placeholder: { en: 'Your name' },
        validation: { min_length: 2 },
    }

    it('keeps the id, the label and required, and resets validation', () => {
        expect(changeType(field, { ...text, type: 'other' }, 'en')).toEqual({
            id: 'f_a',
            type: 'other',
            label: { en: 'Name' },
            required: true,
            placeholder: { en: 'Your name' },
        })
    })

    it('drops the placeholder when the new type has none', () => {
        expect(changeType(field, { ...text, type: 'flag', hasPlaceholder: false }, 'en').placeholder).toBeUndefined()
    })

    it('creates an empty option for a type with options and drops options for one without', () => {
        const asChoice = changeType(field, choice, 'en')

        expect(asChoice.options).toHaveLength(1)
        expect(changeType(asChoice, text, 'en').options).toBeUndefined()
    })
})

describe('base-language text', () => {
    it('writes the base language and keeps the others', () => {
        expect(setBaseText({ en: 'Name', uk: 'Імʼя' }, 'en', 'Full name')).toEqual({ en: 'Full name', uk: 'Імʼя' })
    })

    it('reads a plain string as the base language when first edited', () => {
        expect(setBaseText('Name', 'en', 'Full name')).toEqual({ en: 'Full name' })
        expect(setBaseText(undefined, 'en', 'Full name')).toEqual({ en: 'Full name' })
    })

    it('drops a placeholder that says nothing in any language', () => {
        const field: FormFieldSchema = { id: 'f', type: 'text', label: { en: 'x' }, placeholder: { en: 'hint' } }

        expect(setFieldText(field, 'placeholder', 'en', '').placeholder).toBeUndefined()
        expect(setFieldText({ ...field, placeholder: { en: 'hint', uk: 'підказка' } }, 'placeholder', 'en', '').placeholder).toEqual({ en: '', uk: 'підказка' })
        expect(setFieldText(field, 'label', 'en', '').label).toEqual({ en: '' })
    })
})

describe('setConstraint', () => {
    const field: FormFieldSchema = { id: 'f', type: 'text', label: 'x' }

    it('sets a typed value', () => {
        expect(setConstraint(field, 'min_length', 3).validation).toEqual({ min_length: 3 })
    })

    it('removes the key for null, and an empty validation with it', () => {
        const withTwo = setConstraint(setConstraint(field, 'min_length', 3), 'max_length', 9)

        expect(setConstraint(withTwo, 'min_length', null).validation).toEqual({ max_length: 9 })
        expect('validation' in setConstraint(setConstraint(field, 'min_length', 3), 'min_length', null)).toBe(false)
    })
})

describe('constraintFromInput', () => {
    it('reads an empty input as not set, never as an empty string or NaN', () => {
        for (const kind of ['count', 'number', 'pattern', 'country', 'flag'] as const) {
            expect(constraintFromInput(kind, '')).toBeNull()
            expect(constraintFromInput(kind, '  ')).toBeNull()
        }

        expect(constraintFromInput('number', 'abc')).toBeNull()
    })

    it('sends numbers as numbers, also when the kind will refuse them', () => {
        expect(constraintFromInput('count', '5')).toBe(5)
        expect(constraintFromInput('number', '-2.5')).toBe(-2.5)
        expect(constraintFromInput('count', '-1')).toBe(-1)
    })

    it('uppercases a country and keeps a pattern as typed', () => {
        expect(constraintFromInput('country', 'ua')).toBe('UA')
        expect(constraintFromInput('pattern', '^\\d+$')).toBe('^\\d+$')
    })
})

describe('options', () => {
    const field: FormFieldSchema = { id: 'f', type: 'choice', label: 'x', options: [{ value: 'o_a', label: { en: 'A' } }, 'plain'] }

    it('adds an option with a new value and an empty base label', () => {
        const next = addOption(field, 'en').options ?? []

        expect(next).toHaveLength(3)
        expect(next[2]).toMatchObject({ value: expect.stringMatching(/^o_/), label: { en: '' } })
        expect(next[1]).toEqual({ value: 'plain', label: 'plain' })
    })

    it('removes an option and writes a label in the base language only', () => {
        expect(removeOption(field, 0).options).toHaveLength(1)
        expect(setOptionLabel(field, 0, 'en', 'B').options?.[0]).toEqual({ value: 'o_a', label: { en: 'B' } })
    })
})

it('fills named placeholders', () => {
    expect(fill('Version :version of :name', { version: 3, name: 'Intake' })).toBe('Version 3 of Intake')
})

describe('toggleTypeGroup', () => {
    const known = ['images', 'documents', 'audio', 'video']
    const field: FormFieldSchema = { id: 'f', type: 'file', label: 'x' }

    it('ticks groups in the order they are offered and unticks the last one into no constraint', () => {
        const withAudio = toggleTypeGroup(field, 'accept', 'audio', true, known)
        const both = toggleTypeGroup(withAudio, 'accept', 'images', true, known)

        expect(both.validation).toEqual({ accept: ['images', 'audio'] })

        const one = toggleTypeGroup(both, 'accept', 'images', false, known)

        expect(one.validation).toEqual({ accept: ['audio'] })
        expect('validation' in toggleTypeGroup(one, 'accept', 'audio', false, known)).toBe(false)
    })

    it('reads a type_groups input as not set', () => {
        expect(constraintFromInput('type_groups', 'images')).toBeNull()
    })
})
