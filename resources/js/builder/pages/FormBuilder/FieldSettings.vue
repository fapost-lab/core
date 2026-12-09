<script setup lang="ts">
import { computed } from 'vue'
import { Plus, Trash2 } from '@lucide/vue'
import { Button } from '@fapost/ui/components/button'
import { Checkbox } from '@fapost/ui/components/checkbox'
import { FormField } from '@fapost/ui/components/form-field'
import { Input } from '@fapost/ui/components/input'
import { Label } from '@fapost/ui/components/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@fapost/ui/components/select'
import { Switch } from '@fapost/ui/components/switch'
import type { FieldTypeDescriptor, FormFieldSchema } from '@shared/forms/schema'
import {
    addOption,
    baseTextOf,
    changeType,
    constraintFromInput,
    constraintToInput,
    fill,
    optionsOf,
    removeOption,
    setConstraint,
    setFieldText,
    setOptionLabel,
    setRequired,
    toggleTypeGroup,
} from './editor'
import { messageAt, messageExactly, type Issue } from './errors'
import type { FormRules, FormsTranslations } from './types'

/**
 * The settings of the selected field, drawn from the descriptor of its type: the label, the placeholder when the type
 * has one, the required switch, the options when the type has them, and one control per constraint by its kind. No
 * type is named here; a type the server adds appears with its own constraints. Texts are written in the base language.
 */
const props = defineProps<{
    field: FormFieldSchema
    index: number
    fieldTypes: FieldTypeDescriptor[]
    issues: Issue[]
    base: string
    rules: FormRules
    /** The staff labels of the file type groups by group name, in the order they are offered. */
    typeGroups: Record<string, string>
    disabled: boolean
    t: FormsTranslations
}>()

const emit = defineEmits<{ 'update:field': [field: FormFieldSchema] }>()

const descriptor = computed(() => props.fieldTypes.find((candidate) => candidate.type === props.field.type))
const options = computed(() => optionsOf(props.field))
const idOf = (name: string): string => `field-${name}`
const groupNames = computed(() => Object.keys(props.typeGroups))

function isGroupOn(name: string, group: string): boolean {
    const stored = props.field.validation?.[name]

    return Array.isArray(stored) && stored.includes(group)
}

function update(field: FormFieldSchema): void {
    emit('update:field', field)
}

function onType(type: unknown): void {
    const next = props.fieldTypes.find((candidate) => candidate.type === type)

    if (next !== undefined && next.type !== props.field.type) {
        update(changeType(props.field, next, props.base))
    }
}

function onConstraint(name: string, kind: Parameters<typeof constraintFromInput>[0], raw: unknown): void {
    update(setConstraint(props.field, name, constraintFromInput(kind, String(raw ?? ''))))
}
</script>

<template>
    <section class="flex flex-col gap-4" aria-labelledby="field-settings-title">
        <h2 id="field-settings-title" class="text-sm font-semibold">{{ t.settings.title }}</h2>

        <FormField :id="idOf('type')" :label="t.settings.type" v-slot="{ invalid, describedBy }" :error="messageAt(issues, index, 'type')">
            <Select :model-value="field.type" :disabled="disabled" @update:model-value="onType">
                <SelectTrigger :id="idOf('type')" class="w-full" :aria-invalid="invalid" :aria-describedby="describedBy">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem v-for="candidate in fieldTypes" :key="candidate.type" :value="candidate.type">{{ candidate.label ?? candidate.type }}</SelectItem>
                </SelectContent>
            </Select>
        </FormField>

        <FormField :id="idOf('label')" :label="t.settings.label" v-slot="{ invalid, describedBy }" :error="messageAt(issues, index, 'label')">
            <Input
                :id="idOf('label')"
                :model-value="baseTextOf(field.label, base)"
                :maxlength="rules.maxTextLength"
                :disabled="disabled"
                autocomplete="off"
                :aria-invalid="invalid"
                :aria-describedby="describedBy"
                @update:model-value="update(setFieldText(field, 'label', base, String($event)))"
            />
        </FormField>

        <FormField v-if="descriptor?.hasPlaceholder" :id="idOf('placeholder')" :label="t.settings.placeholder" v-slot="{ invalid, describedBy }" :error="messageAt(issues, index, 'placeholder')">
            <Input
                :id="idOf('placeholder')"
                :model-value="baseTextOf(field.placeholder, base)"
                :maxlength="rules.maxTextLength"
                :disabled="disabled"
                autocomplete="off"
                :aria-invalid="invalid"
                :aria-describedby="describedBy"
                @update:model-value="update(setFieldText(field, 'placeholder', base, String($event)))"
            />
        </FormField>

        <div class="flex items-center justify-between gap-3">
            <Label :for="idOf('required')">{{ t.settings.required }}</Label>
            <Switch :id="idOf('required')" :model-value="field.required === true" :disabled="disabled" @update:model-value="update(setRequired(field, $event === true))" />
        </div>

        <fieldset v-if="descriptor?.hasOptions" class="flex flex-col gap-2">
            <legend class="mb-1 text-sm font-medium">{{ t.settings.options }}</legend>

            <div v-for="(option, position) in options" :key="option.value" class="flex flex-col gap-1">
                <div class="flex items-center gap-1.5">
                    <Input
                        :model-value="baseTextOf(option.label, base)"
                        :maxlength="rules.maxTextLength"
                        :disabled="disabled"
                        autocomplete="off"
                        :aria-label="fill(t.settings.option, { n: position + 1 })"
                        :aria-invalid="messageAt(issues, index, `options.${position}`) !== undefined"
                        @update:model-value="update(setOptionLabel(field, position, base, String($event)))"
                    />
                    <Button
                        v-if="!disabled"
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        :aria-label="fill(t.settings.remove_option, { n: position + 1 })"
                        @click="update(removeOption(field, position))"
                    >
                        <Trash2 aria-hidden="true" />
                    </Button>
                </div>
                <p v-if="messageAt(issues, index, `options.${position}`)" role="alert" class="text-destructive text-[12.5px]">{{ messageAt(issues, index, `options.${position}`) }}</p>
            </div>

            <p v-if="messageExactly(issues, index, 'options')" role="alert" class="text-destructive text-[12.5px]">{{ messageExactly(issues, index, 'options') }}</p>

            <div v-if="!disabled" class="flex items-center gap-3">
                <Button type="button" variant="outline" size="sm" :disabled="options.length >= rules.maxOptions" @click="update(addOption(field, base))">
                    <Plus aria-hidden="true" />
                    {{ t.settings.add_option }}
                </Button>
                <span v-if="options.length >= rules.maxOptions" class="text-muted-foreground text-[13px]">{{ t.settings.options_limit }}</span>
            </div>
        </fieldset>

        <template v-for="constraint in descriptor?.constraints ?? []" :key="constraint.name">
            <div v-if="constraint.kind === 'flag'" class="flex flex-col gap-1">
                <div class="flex items-center justify-between gap-3">
                    <Label :for="idOf(`constraint-${constraint.name}`)">{{ constraint.label ?? constraint.name }}</Label>
                    <Switch
                        :id="idOf(`constraint-${constraint.name}`)"
                        :model-value="field.validation?.[constraint.name] === true"
                        :disabled="disabled"
                        @update:model-value="update(setConstraint(field, constraint.name, $event === true ? true : null))"
                    />
                </div>
                <p v-if="messageAt(issues, index, `validation.${constraint.name}`)" role="alert" class="text-destructive text-[12.5px]">{{ messageAt(issues, index, `validation.${constraint.name}`) }}</p>
            </div>

            <fieldset v-else-if="constraint.kind === 'type_groups'" class="flex flex-col gap-2">
                <legend class="mb-1 text-sm font-medium">{{ constraint.label ?? constraint.name }}</legend>
                <div v-for="group in groupNames" :key="group" class="flex items-center gap-2">
                    <Checkbox
                        :id="idOf(`constraint-${constraint.name}-${group}`)"
                        :model-value="isGroupOn(constraint.name, group)"
                        :disabled="disabled"
                        @update:model-value="update(toggleTypeGroup(field, constraint.name, group, $event === true, groupNames))"
                    />
                    <Label :for="idOf(`constraint-${constraint.name}-${group}`)">{{ typeGroups[group] }}</Label>
                </div>
                <p class="text-muted-foreground text-[13px]">{{ t.settings.type_groups_default }}</p>
                <p v-if="messageAt(issues, index, `validation.${constraint.name}`)" role="alert" class="text-destructive text-[12.5px]">{{ messageAt(issues, index, `validation.${constraint.name}`) }}</p>
            </fieldset>

            <FormField
                v-else
                :id="idOf(`constraint-${constraint.name}`)"
                :label="constraint.label ?? constraint.name"
                :error="messageAt(issues, index, `validation.${constraint.name}`)"
                v-slot="{ invalid, describedBy }"
            >
                <Input
                    :id="idOf(`constraint-${constraint.name}`)"
                    :type="constraint.kind === 'count' || constraint.kind === 'number' ? 'number' : 'text'"
                    :step="constraint.kind === 'count' ? 1 : constraint.kind === 'number' ? 'any' : undefined"
                    :min="constraint.kind === 'count' ? 0 : undefined"
                    :maxlength="constraint.kind === 'country' ? 2 : undefined"
                    :class="{ uppercase: constraint.kind === 'country' }"
                    :model-value="constraintToInput(field.validation?.[constraint.name])"
                    :disabled="disabled"
                    autocomplete="off"
                    :aria-invalid="invalid"
                    :aria-describedby="describedBy"
                    @update:model-value="onConstraint(constraint.name, constraint.kind, $event)"
                />
            </FormField>
        </template>
    </section>
</template>
