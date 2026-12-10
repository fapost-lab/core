<script setup lang="ts">
import { Label } from '@fapost/ui/components/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@fapost/ui/components/select'
import { Switch } from '@fapost/ui/components/switch'
import type { ContentGroupOption } from './types'

/**
 * The group filter and the "show by group" switch of a list whose records are filed in content groups (flows,
 * templates, forms), for the DataTable toolbar. Each screen passes its own labels; anything a screen adds between the
 * two (the flows list's active filter) goes in the default slot.
 */
defineProps<{
  groups: ContentGroupOption[]
  /** The `group` filter as the table holds it: undefined or empty for every group. */
  filter: string | undefined
  /** Whether the rows are shown under their groups. */
  grouped: boolean
  labels: { filter: string; all: string; rows: string }
}>()

const emit = defineEmits<{
  'update:filter': [groupId: string]
  'update:grouped': [grouped: boolean]
}>()

// A select item cannot hold an empty value, so "no filter" is a value of its own.
const ALL = '__all'
</script>

<template>
  <div class="contents">
    <Select :model-value="filter || ALL" @update:model-value="(value) => emit('update:filter', value === ALL ? '' : String(value))">
      <SelectTrigger size="sm" class="w-40" :aria-label="labels.filter">
        <SelectValue />
      </SelectTrigger>
      <SelectContent>
        <SelectItem :value="ALL">{{ labels.all }}</SelectItem>
        <SelectItem v-for="option in groups" :key="option.id" :value="option.id">{{ option.name }}</SelectItem>
      </SelectContent>
    </Select>

    <slot />

    <div class="flex items-center gap-2">
      <Switch id="group-rows" :model-value="grouped" @update:model-value="(value) => emit('update:grouped', value)" />
      <Label for="group-rows" class="text-sm font-normal">{{ labels.rows }}</Label>
    </div>
  </div>
</template>
