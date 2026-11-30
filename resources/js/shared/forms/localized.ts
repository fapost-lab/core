import type { FormOption, LocalizedText } from './schema'

/**
 * A text in one language: the language's own text, else the base language's, else the first non-empty one by language
 * code (a stored map has no order of its own); a plain string is the same in every language.
 */
export function textIn(text: LocalizedText | undefined | null, language: string, base: string): string {
    if (typeof text === 'string') {
        return text
    }

    if (text === null || text === undefined || typeof text !== 'object') {
        return ''
    }

    for (const code of [language, base]) {
        const candidate = text[code]

        if (typeof candidate === 'string' && candidate.trim() !== '') {
            return candidate
        }
    }

    for (const code of Object.keys(text).sort()) {
        const candidate = text[code]

        if (typeof candidate === 'string' && candidate.trim() !== '') {
            return candidate
        }
    }

    return ''
}

/** An option as `{value, label}`: a plain string option is its own value and label. */
export function optionOf(option: FormOption | string): FormOption {
    return typeof option === 'string' ? { value: option, label: option } : option
}
