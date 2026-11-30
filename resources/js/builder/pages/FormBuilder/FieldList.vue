<script setup lang="ts">
import { ChevronDown, ChevronUp, ClipboardList, Plus, Trash2 } from '@lucide/vue'
import { Badge } from '@fapost/ui/components/badge'
import { Button } from '@fapost/ui/components/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@fapost/ui/components/dropdown-menu'
import { EmptyState } from '@fapost/ui/components/empty-state'
import { textIn } from '@shared/forms/localized'
import type { FieldTypeDescriptor, FormFieldSchema } from '@shared/forms/schema'
import { hasIssues, messageAt, type Issue } from './errors'
import type { FormsTranslations } from './types'

/**
 * The form's fields as cards: type, label in the base language, a required badge, and buttons to move or remove. The
 * menu adds a field of any type the server describes. It changes nothing itself; the editor owns the schema.
 */
const props = defineProps<{
    fields: FormFieldSchema[]
    fieldTypes: FieldTypeDescriptor[]
    selectedId: string | null
    issues: Issue[]
    base: string
    maxFields: number
    disabled: boolean
    t: FormsTranslations
}>()

const emit = defineEmits<{
    select: [id: string]
    add: [descriptor: FieldTypeDescriptor]
    move: [index: number, direction: -1 | 1]
    remove: [index: number]
}>()

function typeLabel(field: FormFieldSchema): string {
    const descriptor = props.fieldTypes.find((candidate) => candidate.type === field.type)

    return descriptor?.label ?? field.type
}

function labelOf(field: FormFieldSchema): string {
    return textIn(field.label, props.base, props.base).trim()
}

function atLimit(): boolean {
    return props.fields.length >= props.maxFields
}
</script>

<template>
    <section class="flex flex-col gap-3" aria-labelledby="form-fields-title">
        <div class="flex items-center justify-between gap-2">
            <h2 id="form-fields-title" class="text-sm font-semibold">{{ t.fields.title }}</h2>

            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <Button type="button" size="sm" variant="outline" :disabled="disabled || atLimit()">
                        <Plus aria-hidden="true" />
                        {{ t.fields.add }}
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    <DropdownMenuItem v-for="descriptor in fieldTypes" :key="descriptor.type" @select="emit('add', descriptor)">
                        {{ descriptor.label ?? descriptor.type }}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>

        <p v-if="atLimit()" class="text-muted-foreground text-[13px]">{{ t.fields.limit }}</p>

        <EmptyState v-if="fields.length === 0" :icon="ClipboardList" :title="t.fields.empty" :description="t.fields.empty_hint" class="border-border rounded-xl border border-dashed p-6" />

        <ul v-else class="flex flex-col gap-2">
            <li
                v-for="(field, index) in fields"
                :key="field.id"
                class="bg-card flex items-center gap-1 rounded-xl border p-1.5 transition-colors"
                :class="field.id === selectedId ? 'border-primary ring-primary/20 ring-2' : 'border-border'"
            >
                <button
                    type="button"
                    class="focus-visible:outline-ring flex min-w-0 flex-1 flex-col items-start gap-0.5 rounded-lg px-2 py-1 text-left outline-none focus-visible:outline-2"
                    :aria-current="field.id === selectedId ? 'true' : undefined"
                    @click="emit('select', field.id)"
                >
                    <span class="text-muted-foreground flex items-center gap-1.5 text-xs">
                        {{ typeLabel(field) }}
                        <Badge v-if="field.required" variant="neutral">{{ t.fields.required }}</Badge>
                        <span
                            v-if="hasIssues(issues, index)"
                            class="bg-destructive inline-block size-2 rounded-full"
                            role="img"
                            :aria-label="messageAt(issues, index) ?? t.fields.has_error"
                            :title="t.fields.has_error"
                        />
                    </span>
                    <span class="w-full truncate text-sm font-medium" :class="{ 'text-muted-foreground italic': labelOf(field) === '' }">
                        {{ labelOf(field) || t.fields.untitled }}
                    </span>
                </button>

                <div v-if="!disabled" class="flex shrink-0">
                    <Button type="button" variant="ghost" size="icon-sm" :disabled="index === 0" :aria-label="t.fields.move_up" @click="emit('move', index, -1)">
                        <ChevronUp aria-hidden="true" />
                    </Button>
                    <Button type="button" variant="ghost" size="icon-sm" :disabled="index === fields.length - 1" :aria-label="t.fields.move_down" @click="emit('move', index, 1)">
                        <ChevronDown aria-hidden="true" />
                    </Button>
                    <Button type="button" variant="ghost" size="icon-sm" :aria-label="t.fields.remove" @click="emit('remove', index)">
                        <Trash2 aria-hidden="true" />
                    </Button>
                </div>
            </li>
        </ul>
    </section>
</template>
