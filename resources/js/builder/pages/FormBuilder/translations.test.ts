import { describe, expect, it } from 'vitest'
import type { FormSchema } from '@shared/forms/schema'
import { filledCount, translatableTexts, withTranslation } from './translations'

const schema: FormSchema = {
    fields: [
        { id: 'f_name', type: 'text', label: { en: 'Name', uk: 'Імʼя' }, placeholder: { en: 'Your name' } },
        {
            id: 'f_dept',
            type: 'select',
            label: 'Department',
            options: [{ value: 'o_a', label: { en: 'Sales' } }, 'Support'],
        },
        { id: 'f_terms', type: 'checkbox', label: { en: 'I agree' }, placeholder: { en: '  ' } },
    ],
}

describe('translatableTexts', () => {
    it('lists label, placeholder and each option label by field, in order', () => {
        expect(translatableTexts(schema, 'en').map((text) => [text.key, text.kind, text.fieldIndex, text.optionIndex])).toEqual([
            ['f_name.label', 'label', 0, undefined],
            ['f_name.placeholder', 'placeholder', 0, undefined],
            ['f_dept.label', 'label', 1, undefined],
            ['f_dept.options.o_a', 'option', 1, 0],
            ['f_dept.options.Support', 'option', 1, 1],
            ['f_terms.label', 'label', 2, undefined],
        ])
    })

    it('reads a plain string as the base language and keeps what each language says', () => {
        const texts = translatableTexts(schema, 'en')

        expect(texts[0].values).toEqual({ en: 'Name', uk: 'Імʼя' })
        expect(texts[2].values).toEqual({ en: 'Department' })
        expect(texts[4].values).toEqual({ en: 'Support' })
    })

    it('counts the languages that have a non-blank text', () => {
        expect(filledCount({ en: 'a', uk: ' ', ru: '' }, ['en', 'uk', 'ru'])).toBe(1)
        expect(filledCount({ en: 'a', uk: 'б' }, ['en', 'uk', 'ru'])).toBe(2)
    })
})

describe('withTranslation', () => {
    it('writes one language of one text and leaves the schema it was given as it was', () => {
        const next = withTranslation(schema, 'f_name.label', 'ru', 'Имя', 'en')

        expect(next.fields[0].label).toEqual({ en: 'Name', uk: 'Імʼя', ru: 'Имя' })
        expect(schema.fields[0].label).toEqual({ en: 'Name', uk: 'Імʼя' })
        expect(next.fields[1]).toBe(schema.fields[1])
    })

    it('turns a plain string into a map on the base language', () => {
        expect(withTranslation(schema, 'f_dept.label', 'uk', 'Відділ', 'en').fields[1].label).toEqual({ en: 'Department', uk: 'Відділ' })
    })

    it('writes an option label and turns a plain option into {value, label}', () => {
        const next = withTranslation(withTranslation(schema, 'f_dept.options.o_a', 'uk', 'Продажі', 'en'), 'f_dept.options.Support', 'uk', 'Підтримка', 'en')

        expect(next.fields[1].options).toEqual([
            { value: 'o_a', label: { en: 'Sales', uk: 'Продажі' } },
            { value: 'Support', label: { en: 'Support', uk: 'Підтримка' } },
        ])
    })

    it('removes a cleared translation but keeps the base language even when empty', () => {
        expect(withTranslation(schema, 'f_name.label', 'uk', '', 'en').fields[0].label).toEqual({ en: 'Name' })
        expect(withTranslation(schema, 'f_name.label', 'en', '', 'en').fields[0].label).toEqual({ en: '', uk: 'Імʼя' })
    })

    it('ignores a key that names nothing', () => {
        expect(withTranslation(schema, 'f_missing.label', 'uk', 'x', 'en')).toEqual(schema)
    })
})
