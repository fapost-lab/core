<script lang="ts">
import { AppShell } from '@console/shell'

export default { layout: AppShell }
</script>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Head, router, useForm, usePage } from '@inertiajs/vue3'
import { Pencil, Plus, SearchX, Trash2 } from '@lucide/vue'
import { Badge } from '@fapost/ui/components/badge'
import { Button } from '@fapost/ui/components/button'
import { ConfirmDialog } from '@fapost/ui/components/confirm-dialog'
import { DataTable, type DataTableColumn, type TableDefaults, type TableMeta, type TableState } from '@fapost/ui/components/data-table'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@fapost/ui/components/dialog'
import { EmptyState } from '@fapost/ui/components/empty-state'
import { FormField } from '@fapost/ui/components/form-field'
import { Input } from '@fapost/ui/components/input'
import { relativeTime } from '@fapost/ui/lib/relative-time'
import { interpolate } from '@console/shell'
import type { FormRow, FormsPageProps } from './types'

/**
 * An assistant's forms. A form's fields are edited in the builder, a separate Inertia app, so the edit action is a plain
 * link, and creating a form answers with a location that opens the builder with a full page load.
 */
defineProps<{
  table: { rows: FormRow[]; meta: TableMeta; state: TableState; defaults: TableDefaults & { perPageOptions: number[] } }
  can: { create: boolean; update: boolean; delete: boolean }
  urls: { index: string; store: string }
}>()

/** How a field count is drawn. One place, so the badge look follows the kit when it changes. */
const FIELDS_BADGE = 'neutral' as const

const page = usePage<FormsPageProps>()
const t = computed(() => page.props.translations.console.forms)
const common = computed(() => page.props.translations.console.form)
const tableLabels = computed(() => page.props.translations.console.table)

const columns = computed<DataTableColumn[]>(() => [
  { key: 'name', label: t.value.columns.name, sortable: true },
  { key: 'fieldsCount', label: t.value.columns.fields, align: 'center', class: 'hidden sm:table-cell' },
  { key: 'version', label: t.value.columns.version, sortable: true, align: 'right', class: 'hidden sm:table-cell' },
  { key: 'updatedAt', sortKey: 'updated_at', label: t.value.columns.updated, sortable: true, class: 'hidden md:table-cell' },
])

// The target stays set while the dialog closes, so its text does not change under the closing animation.
const deleteOpen = ref(false)
const rowToDelete = ref<FormRow | null>(null)

function askAboutDelete(row: FormRow): void {
  rowToDelete.value = row
  deleteOpen.value = true
}

function deleteOne(): void {
  if (rowToDelete.value) {
    router.delete(rowToDelete.value.deleteUrl, { preserveScroll: true })
  }
}

const createOpen = ref(false)
const createForm = useForm({ name: '' })

watch(createOpen, (open) => {
  if (open) {
    createForm.reset()
    createForm.clearErrors()
  }
})

function create(url: string): void {
  createForm.post(url)
}
</script>

<template>
  <Head :title="t.title" />

  <div class="flex w-full flex-col gap-5">
    <div class="flex flex-col gap-1">
      <h1 class="font-display text-[28px] leading-tight font-semibold">{{ t.title }}</h1>
      <p class="text-muted-foreground text-sm">{{ t.description }}</p>
    </div>

    <DataTable
      :columns="columns"
      :rows="table.rows"
      :meta="table.meta"
      :state="table.state"
      :defaults="table.defaults"
      :url="urls.index"
      :row-label="(row) => row.name"
      :has-actions="can.update || can.delete"
      :search-label="t.search_label"
    >
      <template #toolbar>
        <Button v-if="can.create" type="button" @click="createOpen = true">
          <Plus aria-hidden="true" />
          {{ t.new }}
        </Button>
      </template>

      <template #cell-name="{ row }">
        <span class="font-medium">{{ row.name }}</span>
      </template>

      <template #cell-fieldsCount="{ row }">
        <Badge :variant="FIELDS_BADGE">{{ row.fieldsCount }}</Badge>
      </template>

      <template #cell-version="{ row }">
        <span class="tabular-nums">{{ row.version }}</span>
      </template>

      <template #cell-updatedAt="{ row }">
        <span v-if="row.updatedAt" class="text-muted-foreground" :title="row.updatedAt">{{ relativeTime(row.updatedAt, page.props.locale) }}</span>
        <span v-else class="text-muted-foreground">—</span>
      </template>

      <template #actions="{ row }">
        <div class="flex justify-end gap-1">
          <Button v-if="can.update" as-child variant="ghost" size="icon-sm">
            <a :href="row.editUrl" :aria-label="interpolate(common.edit_named, { name: row.name })">
              <Pencil aria-hidden="true" />
            </a>
          </Button>
          <Button v-if="can.delete" variant="ghost" size="icon-sm" :aria-label="interpolate(common.delete_named, { name: row.name })" @click="askAboutDelete(row)">
            <Trash2 aria-hidden="true" />
          </Button>
        </div>
      </template>

      <template #empty="{ searching }">
        <EmptyState v-if="searching" :icon="SearchX" :title="tableLabels.empty_search" />
        <EmptyState v-else :title="t.empty" :description="t.empty_hint">
          <Button v-if="can.create" type="button" @click="createOpen = true">
            <Plus aria-hidden="true" />
            {{ t.new }}
          </Button>
        </EmptyState>
      </template>
    </DataTable>

    <Dialog v-model:open="createOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{{ t.new_dialog.title }}</DialogTitle>
          <DialogDescription>{{ t.new_dialog.hint }}</DialogDescription>
        </DialogHeader>

        <form class="flex flex-col gap-5" novalidate @submit.prevent="create(urls.store)">
          <FormField id="new-form-name" :label="t.new_dialog.name" :error="createForm.errors.name" v-slot="{ invalid, describedBy }">
            <Input id="new-form-name" v-model="createForm.name" name="name" required maxlength="255" autocomplete="off" :aria-invalid="invalid" :aria-describedby="describedBy" />
          </FormField>

          <DialogFooter>
            <Button type="button" variant="ghost" @click="createOpen = false">{{ common.cancel }}</Button>
            <Button type="submit" :disabled="createForm.processing">{{ createForm.processing ? common.saving : t.new_dialog.submit }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>

    <ConfirmDialog
      v-model:open="deleteOpen"
      :title="t.delete_one.title"
      :description="interpolate(t.delete_one.description, { name: rowToDelete?.name ?? '' })"
      :confirm-label="common.delete"
      :cancel-label="common.cancel"
      @confirm="deleteOne"
    />
  </div>
</template>
