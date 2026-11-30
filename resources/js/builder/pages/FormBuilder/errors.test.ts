import { describe, expect, it } from 'vitest'
import type { FieldTypeDescriptor, FormSchema } from '@shared/forms/schema'
import { clientIssues, firstFieldOf, hasIssues, messageAt, messageExactly, serverIssues } from './errors'

const types: FieldTypeDescriptor[] = [
    { type: 'text', inputType: 'text', hasOptions: false, hasPlaceholder: true, constraints: [{ name: 'min_length', kind: 'count' }] },
]

describe('serverIssues', () => {
    it('reads schema.fields keys into a field and the failed part', () => {
        const issues = serverIssues({
            'schema.fields.2.label': 'Label needed',
            'schema.fields.0.options.1.label': 'Option label needed',
            'schema.fields.1.validation.min': 'Bad min',
            'schema.fields': 'Too many fields',
            name: 'Name needed',
            version: 'Stale',
        })

        expect(issues).toEqual([
            { field: 2, attribute: 'label', message: 'Label needed' },
            { field: 0, attribute: 'options.1.label', message: 'Option label needed' },
            { field: 1, attribute: 'validation.min', message: 'Bad min' },
            { field: null, attribute: null, message: 'Too many fields' },
        ])
    })

    it('names the first field the server refused', () => {
        expect(firstFieldOf(serverIssues({ 'schema.fields': 'x', 'schema.fields.3.label': 'y' }))).toBe(3)
        expect(firstFieldOf(serverIssues({ name: 'x' }))).toBeNull()
    })
})

describe('lookup', () => {
    const issues = serverIssues({ 'schema.fields.0.options.1.label': 'No label', 'schema.fields.0.options': 'No options' })

    it('finds a part and everything under it, or exactly the part', () => {
        expect(messageAt(issues, 0, 'options.1')).toBe('No label')
        expect(messageAt(issues, 0, 'label')).toBeUndefined()
        expect(messageExactly(issues, 0, 'options')).toBe('No options')
        expect(hasIssues(issues, 0)).toBe(true)
        expect(hasIssues(issues, 1)).toBe(false)
    })
})

describe('clientIssues', () => {
    it('gives the schema check its texts, by code', () => {
        const schema: FormSchema = { fields: [{ id: 'f_ok1', type: 'text', label: 'x', validation: { min_length: -1 } }] }
        const issues = clientIssues(schema, types, '^f_[a-z0-9]+$', { constraint_invalid: 'Not valid here' })

        expect(issues).toEqual([{ field: 0, attribute: 'validation.min_length', message: 'Not valid here' }])
    })

    it('reports an empty field list as a list-level issue', () => {
        expect(clientIssues({ fields: [] }, types, '^f_', { fields_missing: 'Add a field' })).toEqual([{ field: null, attribute: null, message: 'Add a field' }])
    })
})
