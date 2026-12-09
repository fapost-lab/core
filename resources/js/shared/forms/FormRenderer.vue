<script setup lang="ts">
import { computed, ref } from 'vue'
import { rendererOf } from './fieldComponents'
import { optionOf, textIn } from './localized'
import type { FormAnswers, FormFieldSchema } from './schema'
import type { FileUploader } from './upload'

/**
 * A form as a contact fills it in, in one language: the mini app renders it for the contact, and the schema editor
 * renders its preview with the same component, so the two never differ. Its own colours are the contact's screen, not
 * the console's. Every text it shows of its own comes through `selectPlaceholder`. It picks no language itself: for a
 * contact the server sends the texts already in their language, and the editor names the language it previews.
 */
const props = withDefaults(defineProps<{
    fields: FormFieldSchema[]
    answers: FormAnswers
    /** The language the texts are shown in. */
    language: string
    /** The language a text falls back to when it has none in `language`. */
    baseLanguage: string
    /** Shown in a select before an option is picked, when the field has no placeholder of its own. */
    selectPlaceholder?: string
    /** The page's texts by slot (`FormPageText::slot()`), for the fields that have words of their own: a file field's buttons. */
    texts?: Record<string, string>
    /** Sends the files of file fields; without one a file field cannot be used (the editor's preview). */
    uploader?: FileUploader
    /** Prefixes the ids of the inputs, so two renderers on one page do not share ids. */
    idPrefix?: string
}>(), { selectPlaceholder: '', texts: () => ({}), idPrefix: 'form-field' })

const emit = defineEmits<{
    'update:answers': [value: FormAnswers]
    /** Whether a file is still being uploaded, so the page can hold the submit back. */
    'update:busy': [busy: boolean]
}>()

const busyFields = ref<Set<string>>(new Set())

function setBusy(fieldId: string, busy: boolean): void {
    const next = new Set(busyFields.value)

    busy ? next.add(fieldId) : next.delete(fieldId)
    busyFields.value = next
    emit('update:busy', next.size > 0)
}

interface ShownField {
    field: FormFieldSchema
    inputId: string
    label: string
    placeholder: string
    options: Array<{ value: string; label: string }>
}

const shown = computed<ShownField[]>(() => props.fields.map((field) => ({
    field,
    inputId: `${props.idPrefix}-${field.id}`,
    label: textIn(field.label, props.language, props.baseLanguage),
    placeholder: textIn(field.placeholder, props.language, props.baseLanguage),
    options: (field.options ?? []).map((option) => {
        const { value, label } = optionOf(option)

        return { value, label: textIn(label, props.language, props.baseLanguage) || value }
    }),
})))

function update(fieldId: string, value: string | boolean | string[]): void {
    emit('update:answers', { ...props.answers, [fieldId]: value })
}

function listAnswer(fieldId: string): string[] {
    const answer = props.answers[fieldId]

    return Array.isArray(answer) ? answer : []
}

function constraintCount(field: FormFieldSchema, name: string): number | undefined {
    const value = field.validation?.[name]

    return typeof value === 'number' ? value : undefined
}

function groupsOf(field: FormFieldSchema): string[] {
    const value = field.validation?.accept

    return Array.isArray(value) ? value.filter((name): name is string => typeof name === 'string') : []
}

function textAnswer(fieldId: string): string {
    const answer = props.answers[fieldId]

    return typeof answer === 'string' ? answer : ''
}
</script>

<template>
    <div class="flex flex-col gap-5">
        <div v-for="item in shown" :key="item.field.id" class="flex flex-col gap-1.5">
            <template v-if="rendererOf(item.field.type).kind === 'checkbox'">
                <component
                    :is="rendererOf(item.field.type).component"
                    :id="item.inputId"
                    :label="item.label"
                    :required="item.field.required === true"
                    :value="answers[item.field.id] === true"
                    @update:value="update(item.field.id, $event)"
                />
            </template>
            <template v-else>
                <label :for="item.inputId" class="text-sm font-medium text-gray-700">
                    {{ item.label }}
                    <span v-if="item.field.required" class="ml-0.5 text-red-400" aria-hidden="true">*</span>
                </label>
                <component
                    :is="rendererOf(item.field.type).component"
                    v-if="rendererOf(item.field.type).kind === 'file'"
                    :id="item.inputId"
                    :field-id="item.field.id"
                    :groups="groupsOf(item.field)"
                    :max-files="constraintCount(item.field, 'max_files')"
                    :max-size-mb="constraintCount(item.field, 'max_size_mb')"
                    :uploader="uploader"
                    :texts="texts"
                    :value="listAnswer(item.field.id)"
                    @update:value="update(item.field.id, $event)"
                    @update:busy="setBusy(item.field.id, $event)"
                />
                <component
                    :is="rendererOf(item.field.type).component"
                    v-else-if="rendererOf(item.field.type).kind === 'select'"
                    :id="item.inputId"
                    :options="item.options"
                    :placeholder="item.placeholder || selectPlaceholder"
                    :required="item.field.required === true"
                    :value="textAnswer(item.field.id)"
                    @update:value="update(item.field.id, $event)"
                />
                <component
                    :is="rendererOf(item.field.type).component"
                    v-else
                    :id="item.inputId"
                    :input-type="(rendererOf(item.field.type) as { inputType: string }).inputType"
                    :placeholder="item.placeholder"
                    :required="item.field.required === true"
                    :value="textAnswer(item.field.id)"
                    @update:value="update(item.field.id, $event)"
                />
            </template>
        </div>
    </div>
</template>
