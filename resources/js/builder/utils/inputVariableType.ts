/**
 * Maps an input node's `expected_type` (what the user sends) to the variable
 * type persisted in save_to_variable / the schema registry.
 *
 * The variable type stays SEMANTIC (photo, contact, phone…) so pickers and
 * conditions know what the variable means — while the caption clarifies the
 * actual stored shape (a "photo" stores a media reference object, not pixels).
 *
 * Mapping exists because not every expected_type is a valid VariableType:
 * image/document/video/voice/audio are transport subtypes that collapse into
 * the `photo` / `file` media-reference types.
 */
import type {VariableType} from '@builder/dto/types'

export interface StoredTypeInfo {
    /** Backend `VariableType` value persisted in save_to_variable / registry. */
    type: VariableType
    /** Key under `nodes.input.stored_types` of the caption in the variable card's read-only Type row. */
    labelKey: string
}

const FILE: StoredTypeInfo = { type: 'file', labelKey: 'file' }

const MAP: Record<string, StoredTypeInfo> = {
    text:     { type: 'text',     labelKey: 'text' },
    number:   { type: 'number',   labelKey: 'number' },
    email:    { type: 'email',    labelKey: 'email' },
    phone:    { type: 'phone',    labelKey: 'phone' },
    date:     { type: 'date',     labelKey: 'date' },
    select:   { type: 'select',   labelKey: 'select' },
    confirm:  { type: 'confirm',  labelKey: 'confirm' },
    contact:  { type: 'contact',  labelKey: 'contact' },
    location: { type: 'location', labelKey: 'location' },
    image:    { type: 'photo',    labelKey: 'photo' },
    file:     FILE,
    document: FILE,
    video:    FILE,
    voice:    FILE,
    audio:    FILE,
}

const FALLBACK: StoredTypeInfo = { type: 'text', labelKey: 'text' }

/** Resolve the stored-type info for an input `expected_type`. */
export function storedTypeForInput(expectedType: string): StoredTypeInfo {
    return MAP[expectedType] ?? FALLBACK
}
