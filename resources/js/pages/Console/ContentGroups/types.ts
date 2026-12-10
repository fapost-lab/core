import type { ShellPageProps } from '@console/shell'

/** A group as a select offers it, on every screen that files records in groups. */
export interface ContentGroupOption {
  id: string
  name: string
}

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
  columns: { name: string; flows: string; templates: string; forms: string }
  sections: { general: { title: string; description: string } }
  fields: { name: string }
  search_label: string
  empty: string
  empty_hint: string
  delete_selected: string
  delete_one: { title: string; description: string }
  delete_many: { title: string; description: string }
  move: string
  moved: string
  move_dialog: { title: string; description: string; field: string; none: string; submit: string }
  contents: { title: string; description: string; flows: string; templates: string; forms: string }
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
  formsCount: number
  flowsUrl: string | null
  templatesUrl: string | null
  formsUrl: string | null
  editUrl: string
  deleteUrl: string
}

/** What one group holds, with the lists that show it (null where there is nothing to open or the user may not list it). */
export interface ContentGroupContents {
  flows: number
  templates: number
  forms: number
  flowsUrl: string | null
  templatesUrl: string | null
  formsUrl: string | null
}
