import { describe, expect, it } from 'vitest'
import cases from '../../../../tests/Fixtures/forms/schema-cases.json'
import { FIELD_RENDERERS } from './fieldComponents'
import { acceptsConstraint, FILE_TYPE_GROUP_NAMES, schemaErrors, type FieldTypeDescriptor } from './schema'

const types = cases.fieldTypes as FieldTypeDescriptor[]

describe('parity with the server (tests/Fixtures/forms/schema-cases.json)', () => {
    it('has a renderer for every field type the server knows, and no other', () => {
        expect(Object.keys(FIELD_RENDERERS)).toEqual(types.map((type) => type.type))
    })

    it('names the file type groups the server knows, and no other', () => {
        expect([...FILE_TYPE_GROUP_NAMES]).toEqual(cases.fileTypeGroups)
    })

    it('draws each text input with the input type the server names', () => {
        for (const type of types) {
            const renderer = FIELD_RENDERERS[type.type]

            expect(renderer.kind === 'input' ? renderer.inputType : null).toBe(type.inputType)
        }
    })

    it.each(cases.valid.map((item) => [item.name, item.schema] as const))('accepts %s', (_name, schema) => {
        expect(schemaErrors(schema, types, cases.idPattern)).toEqual([])
    })

    const clientCases = cases.invalid.filter((item) => !('serverOnly' in item && item.serverOnly))

    it.each(clientCases.map((item) => [item.name, item.schema, item.error] as const))('refuses %s as the server does', (_name, schema, error) => {
        expect(schemaErrors(schema, types, cases.idPattern)[0]).toEqual(error)
    })
})

describe('schemaErrors', () => {
    it('reports every broken field, not only the first', () => {
        const errors = schemaErrors({
            fields: [
                { id: 'a', type: 'select', label: 'A' },
                { id: 'b', type: 'number', label: 'B', validation: { min: 'x' } },
            ],
        }, types, cases.idPattern)

        expect(errors).toEqual([
            { code: 'options_missing', field: 0, attribute: 'options' },
            { code: 'constraint_invalid', field: 1, attribute: 'validation.min' },
        ])
    })
})

describe('acceptsConstraint', () => {
    it('checks each kind', () => {
        expect(acceptsConstraint('count', 0)).toBe(true)
        expect(acceptsConstraint('count', 1.5)).toBe(false)
        expect(acceptsConstraint('number', -2.5)).toBe(true)
        expect(acceptsConstraint('number', Number.NaN)).toBe(false)
        expect(acceptsConstraint('flag', 'true')).toBe(false)
        expect(acceptsConstraint('pattern', '/x/')).toBe(true)
        expect(acceptsConstraint('country', 'UA')).toBe(true)
        expect(acceptsConstraint('country', 'UKR')).toBe(false)
        expect(acceptsConstraint('type_groups', ['images', 'audio'])).toBe(true)
        expect(acceptsConstraint('type_groups', [])).toBe(true)
        expect(acceptsConstraint('type_groups', ['archives'])).toBe(false)
        expect(acceptsConstraint('type_groups', ['images', 'images'])).toBe(false)
        expect(acceptsConstraint('type_groups', 'images')).toBe(false)
    })
})
