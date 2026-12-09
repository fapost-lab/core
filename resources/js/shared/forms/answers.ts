import type { FormAnswers, FormFieldSchema } from './schema'

/** The answers a new form starts with: a checkbox is unticked, anything else empty. */
export function initialAnswers(fields: FormFieldSchema[]): FormAnswers {
    const answers: FormAnswers = {}

    for (const field of fields) {
        answers[field.id] = field.type === 'checkbox' ? false : ''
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

            return value !== '' && value !== null && value !== undefined
        })
}
