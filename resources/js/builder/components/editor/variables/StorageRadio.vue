<script setup lang="ts">
import {useTranslations} from '@builder/composables/useTranslations'
import type {VariableStorage} from '@builder/dto/types'

withDefaults(defineProps<{
    modelValue: VariableStorage
    disabled?:  boolean
}>(), { disabled: false })

defineEmits<{
    (e: 'update:modelValue', value: VariableStorage): void
}>()

const {t} = useTranslations()
</script>

<template>
    <div class="storage-radio" role="radiogroup" :class="{ 'storage-radio--disabled': disabled }">
        <button
            type="button"
            class="storage-option"
            :class="{ active: modelValue === 'contact' }"
            role="radio"
            :aria-checked="modelValue === 'contact'"
            :disabled="disabled"
            :title="t('variable_editor.storage_contact_title')"
            @click="$emit('update:modelValue', 'contact')"
        >
            <span class="icon">💾</span>
            <span class="label">{{ t('variable_editor.storage_contact') }}</span>
        </button>
        <button
            type="button"
            class="storage-option"
            :class="{ active: modelValue === 'session' }"
            role="radio"
            :aria-checked="modelValue === 'session'"
            :disabled="disabled"
            :title="t('variable_editor.storage_session_title')"
            @click="$emit('update:modelValue', 'session')"
        >
            <span class="icon">⏱</span>
            <span class="label">{{ t('variable_editor.storage_session') }}</span>
        </button>
    </div>
</template>

<style scoped>
.storage-radio {
    display: inline-flex;
    padding: 2px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--surface-2);
    gap: 2px;
}
.storage-option {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 10px;
    border: none;
    border-radius: calc(var(--radius) - 2px);
    background: transparent;
    color: var(--text-2);
    font-size: 12px;
    font-family: inherit;
    cursor: pointer;
    transition: background 120ms, color 120ms;
}
.storage-option:hover:not(.active) {
    color: var(--text);
}
.storage-option.active {
    background: var(--surface);
    color: var(--text);
    box-shadow: var(--shadow-xs);
}
.storage-option .icon {
    font-size: 12px;
    line-height: 1;
}
.storage-option .label {
    user-select: none;
}
.storage-radio--disabled {
    opacity: 0.55;
}
.storage-option:disabled {
    cursor: not-allowed;
}
</style>
