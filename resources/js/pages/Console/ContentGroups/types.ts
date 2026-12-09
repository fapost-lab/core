import type { ShellPageProps } from '@console/shell'

export interface ContentGroupsTranslations {
  title: string
  description: string
  new: string
  navigation: string
  inline_title: string
  inline_name: string
  inline_save: string
  create_title: string
  edit_title: string
  columns: { name: string; flows: string; templates: string }
  sections: { general: { title: string; description: string } }
  fields: { name: string }
  search_label: string
  empty: string
  empty_hint: string
  delete_selected: string
  delete_one: { title: string; description: string }
  delete_many: { title: string; description: string }
}

export type ContentGroupsPageProps = ShellPageProps & {
  translations: ShellPageProps['translations'] & {
    console: ShellPageProps['translations']['console'] & { content_groups: ContentGroupsTranslations }
  }
}

export interface ContentGroupRow extends Record<string, unknown> {
  id: string
  name: string
  flowsCount: number
  templatesCount: number
  editUrl: string
  deleteUrl: string
}
