import { optionOf } from '@shared/forms/localized'
import type { FormFieldSchema, FormSchema, LocalizedText } from '@shared/forms/schema'

/**
 * The texts of a form a translator works on, and writing one language of one of them back. The Translations tab is
 * built on these; the schema they read and return is the editor's own state, so a translation is saved with the rest.
 */

export type TranslatableKind = 'label' | 'placeholder' | 'option'

export interface TranslatableText {
    /** Stable while the form is edited: the field's id and what the text is, never a position. */
    key: string
    fieldIndex: number
    kind: TranslatableKind
    optionIndex?: number
    /** The text per language, as stored; a plain string is the base language's. */
    values: Record<string, string>
}

function valuesOf(text: LocalizedText | undefined | null, base: string): Record<string, string> {
    if (typeof text === 'string') {
        return { [base]: text }
    }

    if (text === null || text === undefined || typeof text !== 'object') {
        return {}
    }

    return Object.fromEntries(Object.entries(text).filter(([, value]) => typeof value === 'string'))
}

function hasText(text: LocalizedText | undefined | null): boolean {
    return typeof text === 'string'
        ? text.trim() !== ''
        : Object.values(text ?? {}).some((value) => typeof value === 'string' && value.trim() !== '')
}

function keyOf(field: FormFieldSchema, kind: TranslatableKind, optionValue?: string): string {
    return kind === 'option' ? `${field.id}.options.${optionValue}` : `${field.id}.${kind}`
}

/** Every text of every field, in the order the form shows them: label, placeholder when it has one, each option's label. */
export function translatableTexts(schema: FormSchema, base: string): TranslatableText[] {
    const texts: TranslatableText[] = []

    schema.fields.forEach((field, fieldIndex) => {
        texts.push({ key: keyOf(field, 'label'), fieldIndex, kind: 'label', values: valuesOf(field.label, base) })

        if (hasText(field.placeholder)) {
            texts.push({ key: keyOf(field, 'placeholder'), fieldIndex, kind: 'placeholder', values: valuesOf(field.placeholder, base) })
        }

        ;(field.options ?? []).forEach((raw, optionIndex) => {
            const option = optionOf(raw)

            texts.push({ key: keyOf(field, 'option', option.value), fieldIndex, kind: 'option', optionIndex, values: valuesOf(option.label, base) })
        })
    })

    return texts
}

/** How many of `languages` have a text in `values`; an empty or blank text is not translated. */
export function filledCount(values: Record<string, string>, languages: string[]): number {
    return languages.filter((code) => (values[code] ?? '').trim() !== '').length
}

function withLanguage(text: LocalizedText | undefined | null, lang: string, value: string, base: string): Record<string, string> {
    const map = valuesOf(text, base)

    if (value === '' && lang !== base) {
        delete map[lang]
    } else {
        map[lang] = value
    }

    return map
}

/** The schema with one language of one text set (immutable); a cleared translation is removed, the base text is kept empty. */
export function withTranslation(schema: FormSchema, key: string, lang: string, text: string, base: string): FormSchema {
    return {
        ...schema,
        fields: schema.fields.map((field) => {
            if (key === keyOf(field, 'label')) {
                return { ...field, label: withLanguage(field.label, lang, text, base) }
            }

            if (key === keyOf(field, 'placeholder')) {
                return { ...field, placeholder: withLanguage(field.placeholder, lang, text, base) }
            }

            if (!field.options?.some((raw) => key === keyOf(field, 'option', optionOf(raw).value))) {
                return field
            }

            return {
                ...field,
                options: field.options.map((raw) => {
                    const option = optionOf(raw)

                    return key === keyOf(field, 'option', option.value)
                        ? { ...option, label: withLanguage(option.label, lang, text, base) }
                        : raw
                }),
            }
        }),
    }
}
