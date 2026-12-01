import { schemaErrors, type FieldTypeDescriptor, type SchemaError, type SchemaErrorCode } from '@shared/forms/schema'
import type { FormSchema } from '@shared/forms/schema'

/**
 * The errors a form shows next to its fields, from the two places they come from: the client's own check of the
 * schema, and the server's refusal. Both are reduced to the field's position and the failed part of the field
 * (`label`, `options.1.label`, `validation.min`), so a card or a setting asks for its own.
 */

export interface Issue {
    /** The field's position in `fields`; null for the list as a whole. */
    field: number | null
    /** The failed part of the field; null for the field as a whole. */
    attribute: string | null
    message: string
}

/** The client's errors with their texts; a code without a text of its own is shown as the code. */
export function clientIssues(
    schema: FormSchema,
    types: FieldTypeDescriptor[],
    idPattern: string,
    messages: Record<string, string>,
): Issue[] {
    return schemaErrors(schema, types, idPattern).map((error: SchemaError) => ({
        field: error.field,
        attribute: error.attribute,
        message: messages[error.code as SchemaErrorCode] ?? error.code,
    }))
}

const SERVER_KEY = /^schema\.fields(?:\.(\d+)(?:\.(.+))?)?$/

/** The server's errors that name a field or the field list, as `schema.fields.N.<attribute>` keys. */
export function serverIssues(errors: Record<string, string>): Issue[] {
    const issues: Issue[] = []

    for (const [key, message] of Object.entries(errors)) {
        const match = SERVER_KEY.exec(key)

        if (match !== null) {
            issues.push({ field: match[1] === undefined ? null : Number(match[1]), attribute: match[2] ?? null, message })
        }
    }

    return issues
}

/** The message at a field's part: `attribute` alone matches the part and everything under it (`options` and `options.1.label`). */
export function messageAt(issues: Issue[], field: number | null, attribute: string | null = null): string | undefined {
    return issues.find((issue) => (
        issue.field === field
        && (attribute === null
            ? issue.attribute === null
            : issue.attribute === attribute || (issue.attribute?.startsWith(`${attribute}.`) ?? false))
    ))?.message
}

/** Whether a field has any error at all, in any of its parts. */
export function hasIssues(issues: Issue[], field: number): boolean {
    return issues.some((issue) => issue.field === field)
}

/** The first field the server names, so the editor can open it. */
export function firstFieldOf(issues: Issue[]): number | null {
    return issues.find((issue) => issue.field !== null)?.field ?? null
}

/** The message of exactly this part, not of the parts under it: the list of options as a whole, not one option. */
export function messageExactly(issues: Issue[], field: number | null, attribute: string | null): string | undefined {
    return issues.find((issue) => issue.field === field && issue.attribute === attribute)?.message
}
