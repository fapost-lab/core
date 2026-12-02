<script setup lang="ts">
import { computed } from 'vue'
import { rendererOf } from './fieldComponents'
import { optionOf, textIn } from './localized'
import type { FormAnswers, FormFieldSchema } from './schema'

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
    /** Prefixes the ids of the inputs, so two renderers on one page do not share ids. */
    idPrefix?: string
}>(), { selectPlaceholder: '', idPrefix: 'form-field' })

const emit = defineEmits<{ 'update:answers': [value: FormAnswers] }>()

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

function update(fieldId: string, value: string | boolean): void {
    emit('update:answers', { ...props.answers, [fieldId]: value })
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
                    v-if="rendererOf(item.field.type).kind === 'select'"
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
