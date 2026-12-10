import type { ShellPageProps } from '@console/shell'

export type ExportStatus = 'queued' | 'building' | 'ready' | 'failed'

/** The latest export, as `DataExportPresenter` builds it: times are ISO 8601 UTC, a failure is `size_limit` or `failed`. */
export interface ExportState {
  id: string
  status: ExportStatus
  requestedAt: string
  requestedBy: string
  expiresAt: string | null
  sizeBytes: number | null
  failure: 'size_limit' | 'failed' | null
  downloadUrl: string | null
  deleteUrl: string | null
}

export interface DataExportTranslations {
  navigation: string
  title: string
  description: string
  requested: string
  already_active: string
  deleted: string
  still_building: string
  what_title: string
  what_items: string[]
  not_title: string
  not_items: string[]
  note: string
  start: string
  starting: string
  building_title: string
  building: string
  ready_title: string
  ready_size: string
  ready_until: string
  requested_by: string
  download: string
  delete_file: string
  deleting: string
  delete_confirm_title: string
  delete_confirm: string
  failed_title: string
  failed: string
  failed_size: string
  retry: string
  deletion_notice: string
  sizes: { b: string; kb: string; mb: string; gb: string }
}

export type DataExportPageProps = ShellPageProps & {
  translations: { console: ShellPageProps['translations']['console'] & { data_export: DataExportTranslations } }
}
