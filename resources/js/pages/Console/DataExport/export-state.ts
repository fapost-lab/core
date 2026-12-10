import type { DataExportTranslations, ExportState } from './types'

/** What the page shows for the latest export. */
export type Phase = 'empty' | 'building' | 'ready' | 'failed' | 'too_large'

export function phaseOf(state: ExportState | null, now: number = Date.now()): Phase {
  if (state === null) {
    return 'empty'
  }

  if (state.status === 'queued' || state.status === 'building') {
    return 'building'
  }

  if (state.status === 'failed') {
    return state.failure === 'size_limit' ? 'too_large' : 'failed'
  }

  // A ready export past its expiry is not downloadable and is as good as gone (the server removes it when asked
  // again, the sweep within the hour): the page offers a fresh export, not an error.
  return state.downloadUrl === null || (state.expiresAt !== null && Date.parse(state.expiresAt) <= now) ? 'empty' : 'ready'
}

/** Whether the page keeps asking the server about progress. */
export function isPolling(state: ExportState | null): boolean {
  return state !== null && (state.status === 'queued' || state.status === 'building')
}

/** A size written for people, in the reader's units: 1536 → "1.5 KB". */
export function formatBytes(bytes: number | null, units: DataExportTranslations['sizes']): string {
  if (bytes === null || bytes < 0) {
    return `0 ${units.b}`
  }

  const steps: [number, string][] = [
    [1024 ** 3, units.gb],
    [1024 ** 2, units.mb],
    [1024, units.kb],
  ]

  for (const [size, unit] of steps) {
    if (bytes >= size) {
      return `${(bytes / size).toFixed(1).replace(/\.0$/, '')} ${unit}`
    }
  }

  return `${bytes} ${units.b}`
}
