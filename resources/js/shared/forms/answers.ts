import type { FormAnswers, FormFieldSchema } from './schema'

/** The answers a new form starts with: a checkbox is unticked, a file field holds no file, anything else is empty. */
export function initialAnswers(fields: FormFieldSchema[]): FormAnswers {
    const answers: FormAnswers = {}

    for (const field of fields) {
        answers[field.id] = field.type === 'checkbox' ? false : field.type === 'file' ? [] : ''
    }

    return answers
}

/** Whether every required field has an answer; the server checks the rest. */
export function requiredAnswered(fields: FormFieldSchema[], answers: FormAnswers): boolean {
    return fields
        .filter((field) => field.required)
        .every((field) => {
            const value = answers[field.id]

            if (field.type === 'checkbox') {
                return value === true
            }

            if (field.type === 'file') {
                return Array.isArray(value) && value.length > 0
            }

            return value !== '' && value !== null && value !== undefined
        })
}
