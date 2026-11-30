<script setup lang="ts">
/** A field answered by typing: text, number, email, phone or date, told apart by the input type. */
const props = withDefaults(defineProps<{
    id: string
    inputType: string
    placeholder?: string
    required?: boolean
    value?: string
}>(), { placeholder: '', required: false, value: '' })

const emit = defineEmits<{ 'update:value': [value: string] }>()

function onInput(event: Event): void {
    emit('update:value', (event.target as HTMLInputElement).value)
}

const inputMode = props.inputType === 'number' ? 'decimal' : undefined
</script>

<template>
    <input
        :id="id"
        :type="inputType"
        :inputmode="inputMode"
        :placeholder="placeholder"
        :required="required"
        :value="value"
        class="w-full rounded-xl border border-gray-200 bg-white px-4 py-3 text-base text-gray-900 focus:border-blue-400 focus:outline-none"
        @input="onInput"
    />
</template>
