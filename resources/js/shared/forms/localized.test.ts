import { describe, expect, it } from 'vitest'
import { optionOf, textIn } from './localized'

describe('textIn', () => {
    it('reads a plain string in every language', () => {
        expect(textIn('Name', 'ru', 'en')).toBe('Name')
    })

    it('takes the language, then the base, then the first by code', () => {
        expect(textIn({ en: 'Name', ru: 'Имя' }, 'ru', 'en')).toBe('Имя')
        expect(textIn({ en: 'Name', ru: ' ' }, 'ru', 'en')).toBe('Name')
        expect(textIn({ uk: 'Імʼя', de: 'Name' }, 'ru', 'en')).toBe('Name')
        expect(textIn(undefined, 'ru', 'en')).toBe('')
    })
})

describe('optionOf', () => {
    it('turns a plain option into its own value and label', () => {
        expect(optionOf('Sales')).toEqual({ value: 'Sales', label: 'Sales' })
        expect(optionOf({ value: 'o_1', label: { en: 'HR' } })).toEqual({ value: 'o_1', label: { en: 'HR' } })
    })
})
