import type { ShellPageProps } from '@console/shell'

export interface FormsTranslations {
  title: string
  description: string
  new: string
  columns: { name: string; fields: string; version: string; updated: string }
  search_label: string
  empty: string
  empty_hint: string
  new_dialog: { title: string; hint: string; name: string; submit: string }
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
  editUrl: string
  deleteUrl: string
}
