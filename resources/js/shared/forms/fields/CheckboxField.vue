<script setup lang="ts">
/** A field answered by ticking a box; its label sits beside the box. */
withDefaults(defineProps<{
    id: string
    label: string
    required?: boolean
    value?: boolean
}>(), { required: false, value: false })

const emit = defineEmits<{ 'update:value': [value: boolean] }>()

function onChange(event: Event): void {
    emit('update:value', (event.target as HTMLInputElement).checked)
}
</script>

<template>
    <label class="flex cursor-pointer items-center gap-3">
        <input :id="id" type="checkbox" class="h-5 w-5 rounded" :required="required" :checked="value" @change="onChange" />
        <span class="text-sm text-gray-700">{{ label }}</span>
    </label>
</template>
