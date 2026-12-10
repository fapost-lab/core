<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { Button } from '@fapost/ui/components/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@fapost/ui/components/dialog'
import { FormField } from '@fapost/ui/components/form-field'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@fapost/ui/components/select'
import { interpolate } from '@console/shell'
import type { ContentGroupOption } from '../Flows/types'
import type { ContentGroupsPageProps } from './types'

/**
 * Files one record of a list (a template, a form) in a group, or takes it out of one, without opening its form. The
 * server answers with a redirect back, so the list keeps its search, sort and page.
 */
const props = defineProps<{
  /** The record's name, shown in the description. */
  name: string
  groups: ContentGroupOption[]
  /** The record's current group; one that is not among the options starts as "no group". */
  groupId: string | null
  submitUrl: string
}>()

const open = defineModel<boolean>('open', { default: false })

// A select item cannot hold an empty value, so "no group" is a value of its own.
const NO_GROUP = '__none'

const page = usePage<ContentGroupsPageProps>()
const t = computed(() => page.props.translations.console.content_groups)
const common = computed(() => page.props.translations.console.form)

const selected = ref(NO_GROUP)
const processing = ref(false)
const error = ref<string | undefined>(undefined)

function initialValue(): string {
  return props.groupId !== null && props.groups.some((group) => group.id === props.groupId) ? props.groupId : NO_GROUP
}

// Every opening starts from the record's current group, whatever an earlier opening left behind.
watch(open, (isOpen) => {
  if (isOpen) {
    selected.value = initialValue()
    error.value = undefined
  }
})

function submit(): void {
  router.patch(
    props.submitUrl,
    { content_group_id: selected.value === NO_GROUP ? null : selected.value },
    {
      preserveScroll: true,
      onStart: () => {
        processing.value = true
        error.value = undefined
      },
      onError: (errors) => {
        error.value = errors.content_group_id
      },
      onSuccess: () => {
        open.value = false
      },
      onFinish: () => {
        processing.value = false
      },
    },
  )
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader>
        <DialogTitle>{{ t.move_dialog.title }}</DialogTitle>
        <DialogDescription>{{ interpolate(t.move_dialog.description, { name }) }}</DialogDescription>
      </DialogHeader>

      <form class="flex flex-col gap-5" novalidate @submit.prevent="submit">
        <FormField id="move-content-group" :label="t.move_dialog.field" :error="error" v-slot="{ invalid, describedBy }">
          <Select v-model="selected">
            <SelectTrigger id="move-content-group" class="w-full" :aria-invalid="invalid" :aria-describedby="describedBy">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem :value="NO_GROUP">{{ t.move_dialog.none }}</SelectItem>
              <SelectItem v-for="group in groups" :key="group.id" :value="group.id">{{ group.name }}</SelectItem>
            </SelectContent>
          </Select>
        </FormField>

        <DialogFooter>
          <Button type="button" variant="ghost" @click="open = false">{{ common.cancel }}</Button>
          <Button type="submit" :disabled="processing">{{ processing ? common.saving : t.move_dialog.submit }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
