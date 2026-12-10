<script lang="ts">
import { AppShell } from '@console/shell'

export default { layout: AppShell }
</script>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Head, router, useForm, usePage } from '@inertiajs/vue3'
import { EllipsisVertical, FolderInput, Pencil, Plus, SearchX, Trash2 } from '@lucide/vue'
import { Badge } from '@fapost/ui/components/badge'
import { Button } from '@fapost/ui/components/button'
import { ConfirmDialog } from '@fapost/ui/components/confirm-dialog'
import { DataTable, type DataTableColumn, type TableDefaults, type TableMeta, type TableState } from '@fapost/ui/components/data-table'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@fapost/ui/components/dialog'
import { EmptyState } from '@fapost/ui/components/empty-state'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@fapost/ui/components/dropdown-menu'
import { FormField } from '@fapost/ui/components/form-field'
import { Input } from '@fapost/ui/components/input'
import { Label } from '@fapost/ui/components/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@fapost/ui/components/select'
import { Switch } from '@fapost/ui/components/switch'
import { relativeTime } from '@fapost/ui/lib/relative-time'
import { interpolate } from '@console/shell'
import MoveToGroupDialog from '../ContentGroups/MoveToGroupDialog.vue'
import type { ContentGroupOption } from '../Flows/types'
import type { ContentGroupsPageProps } from '../ContentGroups/types'
import type { FormRow, FormsPageProps } from './types'

/**
 * An assistant's forms. A form's fields are edited in the builder, a separate Inertia app, so the edit action is a plain
 * link, and creating a form answers with a location that opens the builder with a full page load.
 */
const props = defineProps<{
  table: { rows: FormRow[]; meta: TableMeta; state: TableState; defaults: TableDefaults & { perPageOptions: number[] } }
  groups: ContentGroupOption[]
  can: { create: boolean; update: boolean; delete: boolean }
  urls: { index: string; store: string }
}>()

/** How a field count is drawn. One place, so the badge look follows the kit when it changes. */
const FIELDS_BADGE = 'neutral' as const

// A select item cannot hold an empty value, so "no filter" and "no group" are values of their own.
const ALL = '__all'
const NO_GROUP = '__none'

const page = usePage<FormsPageProps & ContentGroupsPageProps>()
const t = computed(() => page.props.translations.console.forms)
const common = computed(() => page.props.translations.console.form)
const tableLabels = computed(() => page.props.translations.console.table)

const columns = computed<DataTableColumn[]>(() => [
  { key: 'name', label: t.value.columns.name, sortable: true },
  { key: 'groupName', sortKey: 'group_name', label: t.value.columns.group, sortable: true, class: 'hidden md:table-cell' },
  { key: 'fieldsCount', label: t.value.columns.fields, align: 'center', class: 'hidden sm:table-cell' },
  { key: 'version', label: t.value.columns.version, sortable: true, align: 'right', class: 'hidden sm:table-cell' },
  { key: 'updatedAt', sortKey: 'updated_at', label: t.value.columns.updated, sortable: true, class: 'hidden md:table-cell' },
])

const hasMenu = computed(() => props.can.update || props.can.delete)

function groupOf(row: FormRow): { key: string; label: string } {
  return { key: row.groupId ?? '', label: row.groupName ?? t.value.ungrouped }
}

// The targets stay set while a dialog closes, so its text does not change under the closing animation.
const moveOpen = ref(false)
const rowToMove = ref<FormRow | null>(null)

function askAboutMove(row: FormRow): void {
  rowToMove.value = row
  moveOpen.value = true
}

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
const createForm = useForm<{ name: string; content_group_id: string | null }>({ name: '', content_group_id: null })

const createGroupValue = computed({
  get: () => createForm.content_group_id ?? NO_GROUP,
  set: (value: string) => {
    createForm.content_group_id = value === NO_GROUP ? null : value
  },
})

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
      :group-of="groupOf"
    >
      <template #toolbar="{ filters, setFilter, group, setGroup }">
        <Select :model-value="filters.group ?? ALL" @update:model-value="(value) => setFilter('group', value === ALL ? '' : String(value))">
          <SelectTrigger size="sm" class="w-40" :aria-label="t.filters.group">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem :value="ALL">{{ t.filters.group_all }}</SelectItem>
            <SelectItem v-for="option in groups" :key="option.id" :value="option.id">{{ option.name }}</SelectItem>
          </SelectContent>
        </Select>

        <div class="flex items-center gap-2">
          <Switch id="group-rows" :model-value="group !== ''" @update:model-value="(value) => setGroup(value ? 'group' : '')" />
          <Label for="group-rows" class="text-sm font-normal">{{ t.group_rows }}</Label>
        </div>

        <Button v-if="can.create" type="button" @click="createOpen = true">
          <Plus aria-hidden="true" />
          {{ t.new }}
        </Button>
      </template>

      <template #cell-name="{ row }">
        <span class="font-medium">{{ row.name }}</span>
      </template>

      <template #cell-groupName="{ row }">
        <span v-if="row.groupName">{{ row.groupName }}</span>
        <span v-else class="text-muted-foreground">—</span>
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

          <DropdownMenu v-if="hasMenu">
            <DropdownMenuTrigger as-child>
              <Button variant="ghost" size="icon-sm" :aria-label="interpolate(t.actions_for, { name: row.name })">
                <EllipsisVertical aria-hidden="true" />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
              <DropdownMenuItem v-if="can.update" @select="askAboutMove(row)">
                <FolderInput aria-hidden="true" />
                {{ page.props.translations.console.content_groups.move }}
              </DropdownMenuItem>
              <template v-if="can.delete">
                <DropdownMenuSeparator v-if="can.update" />
                <DropdownMenuItem variant="destructive" @select="askAboutDelete(row)">
                  <Trash2 aria-hidden="true" />
                  {{ common.delete }}
                </DropdownMenuItem>
              </template>
            </DropdownMenuContent>
          </DropdownMenu>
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

          <FormField id="new-form-group" :label="t.new_dialog.group" :error="createForm.errors.content_group_id" v-slot="{ invalid, describedBy }">
            <Select v-model="createGroupValue">
              <SelectTrigger id="new-form-group" class="w-full" :aria-invalid="invalid" :aria-describedby="describedBy">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem :value="NO_GROUP">{{ t.new_dialog.group_none }}</SelectItem>
                <SelectItem v-for="option in groups" :key="option.id" :value="option.id">{{ option.name }}</SelectItem>
              </SelectContent>
            </Select>
          </FormField>

          <DialogFooter>
            <Button type="button" variant="ghost" @click="createOpen = false">{{ common.cancel }}</Button>
            <Button type="submit" :disabled="createForm.processing">{{ createForm.processing ? common.saving : t.new_dialog.submit }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>

    <MoveToGroupDialog
      v-model:open="moveOpen"
      :name="rowToMove?.name ?? ''"
      :groups="groups"
      :group-id="rowToMove?.groupId ?? null"
      :submit-url="rowToMove?.groupUrl ?? ''"
    />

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
