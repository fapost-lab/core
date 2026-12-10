import { describe, expect, it } from 'vitest'
import { formatBytes, isPolling, phaseOf } from './export-state'
import type { ExportState } from './types'

const units = { b: 'B', kb: 'KB', mb: 'MB', gb: 'GB' }

function state(over: Partial<ExportState>): ExportState {
  return {
    id: '1',
    status: 'ready',
    requestedAt: '2026-12-10T10:00:00.000Z',
    requestedBy: 'admin@example.com',
    expiresAt: '2026-12-17T10:00:00.000Z',
    sizeBytes: 2048,
    failure: null,
    downloadUrl: '/admin/data-export/1/download',
    deleteUrl: '/admin/data-export/1',
    ...over,
  }
}

describe('phaseOf', () => {
  const now = Date.parse('2026-12-11T00:00:00.000Z')

  it('is empty before the first request', () => {
    expect(phaseOf(null, now)).toBe('empty')
  })

  it('is building while queued or building', () => {
    expect(phaseOf(state({ status: 'queued' }), now)).toBe('building')
    expect(phaseOf(state({ status: 'building' }), now)).toBe('building')
  })

  it('tells a too-large workspace from any other failure', () => {
    expect(phaseOf(state({ status: 'failed', failure: 'size_limit' }), now)).toBe('too_large')
    expect(phaseOf(state({ status: 'failed', failure: 'failed' }), now)).toBe('failed')
  })

  it('is ready only while downloadable and not past its expiry', () => {
    expect(phaseOf(state({}), now)).toBe('ready')
    expect(phaseOf(state({ downloadUrl: null }), now)).toBe('empty')
    expect(phaseOf(state({ expiresAt: '2026-12-10T23:00:00.000Z' }), now)).toBe('empty')
  })
})

describe('isPolling', () => {
  it('asks the server only while an export is in progress', () => {
    expect(isPolling(null)).toBe(false)
    expect(isPolling(state({ status: 'queued' }))).toBe(true)
    expect(isPolling(state({ status: 'building' }))).toBe(true)
    expect(isPolling(state({ status: 'ready' }))).toBe(false)
    expect(isPolling(state({ status: 'failed' }))).toBe(false)
  })
})

describe('formatBytes', () => {
  it('writes sizes in the reader’s units', () => {
    expect(formatBytes(null, units)).toBe('0 B')
    expect(formatBytes(512, units)).toBe('512 B')
    expect(formatBytes(1536, units)).toBe('1.5 KB')
    expect(formatBytes(5 * 1024 ** 2, units)).toBe('5 MB')
    expect(formatBytes(3.25 * 1024 ** 3, units)).toBe('3.3 GB')
  })
})
