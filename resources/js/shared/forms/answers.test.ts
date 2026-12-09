import { describe, expect, it } from 'vitest'
import { initialAnswers, requiredAnswered } from './answers'

describe('the answers of a hosted form', () => {
    const fields = [
        { id: 'a', type: 'text', label: 'A', required: true },
        { id: 'b', type: 'checkbox', label: 'B', required: true },
        { id: 'c', type: 'text', label: 'C' },
    ]

    it('starts with a checkbox unticked and the rest empty', () => {
        expect(initialAnswers(fields)).toEqual({ a: '', b: false, c: '' })
    })

    it('wants every required field answered and a required checkbox ticked', () => {
        expect(requiredAnswered(fields, { a: '', b: false, c: '' })).toBe(false)
        expect(requiredAnswered(fields, { a: 'x', b: false, c: '' })).toBe(false)
        expect(requiredAnswered(fields, { a: 'x', b: true, c: '' })).toBe(true)
    })
})
