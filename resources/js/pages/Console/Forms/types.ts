import type { ShellPageProps } from '@console/shell'

export interface FormsTranslations {
  title: string
  description: string
  new: string
  columns: { name: string; group: string; fields: string; version: string; updated: string }
  search_label: string
  filters: { group: string; group_all: string }
  group_rows: string
  ungrouped: string
  actions_for: string
  empty: string
  empty_hint: string
  new_dialog: { title: string; hint: string; name: string; group: string; group_none: string; submit: string }
  delete_one: { title: string; description: string }
}

export type FormsPageProps = ShellPageProps & {
  translations: ShellPageProps['translations'] & {
    console: ShellPageProps['translations']['console'] & { forms: FormsTranslations }
  }
}

export interface FormRow extends Record<string, unknown> {
  id: string
  name: string
  fieldsCount: number
  version: number
  updatedAt: string | null
  groupId: string | null
  groupName: string | null
  editUrl: string
  groupUrl: string
  deleteUrl: string
}
