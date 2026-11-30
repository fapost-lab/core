<script setup lang="ts">
/** A field answered by picking one option; the answer is the option's value, the contact reads its label. */
withDefaults(defineProps<{
    id: string
    options: Array<{ value: string; label: string }>
    placeholder?: string
    required?: boolean
    value?: string
}>(), { placeholder: '', required: false, value: '' })

const emit = defineEmits<{ 'update:value': [value: string] }>()

function onChange(event: Event): void {
    emit('update:value', (event.target as HTMLSelectElement).value)
}
</script>

<template>
    <select
        :id="id"
        :required="required"
        :value="value"
        class="w-full rounded-xl border border-gray-200 bg-white px-4 py-3 text-base text-gray-900 focus:border-blue-400 focus:outline-none"
        @change="onChange"
    >
        <option value="" disabled>{{ placeholder }}</option>
        <option v-for="option in options" :key="option.value" :value="option.value">{{ option.label }}</option>
    </select>
</template>
