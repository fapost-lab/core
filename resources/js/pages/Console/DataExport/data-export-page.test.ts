// @vitest-environment happy-dom
import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import Index from './Index.vue'
import type { ExportState } from './types'

const { page, post, deleteRequest, usePoll, pollStart, pollStop } = vi.hoisted(() => {
  const pollStart = vi.fn()
  const pollStop = vi.fn()

  return {
    page: { props: {} as Record<string, unknown>, url: '/admin/data-export' },
    post: vi.fn(),
    deleteRequest: vi.fn(),
    usePoll: vi.fn(() => ({ start: pollStart, stop: pollStop })),
    pollStart,
    pollStop,
  }
})

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  usePage: () => page,
  useForm: () => ({ processing: false, post, delete: deleteRequest }),
  usePoll,
  Head: defineComponent({ setup: () => () => null }),
}))

const translations = {
  console: {
    form: { cancel: 'Cancel' },
    data_export: {
      navigation: 'Data export',
      title: 'Data export',
      description: 'Download a copy.',
      what_title: 'What the archive contains',
      what_items: ['Contacts', 'Conversations'],
      not_title: 'What it does not contain',
      not_items: ['Secrets'],
      note: 'Available for :days days.',
      start: 'Export data',
      starting: 'Requesting…',
      building_title: 'Preparing the export…',
      building: 'It can take minutes.',
      ready_title: 'The export is ready',
      ready_size: 'Size: :size',
      ready_until: 'Available until :time',
      requested_by: 'Requested by :who on :time.',
      download: 'Download (:size)',
      delete_file: 'Delete file',
      deleting: 'Deleting…',
      delete_confirm_title: 'Delete the export file?',
      delete_confirm: 'Removed for good.',
      failed_title: 'The export could not be built',
      failed: 'Something went wrong.',
      failed_size: 'Too large for one export.',
      retry: 'Try again',
      deletion_notice: 'Deletion on :time.',
      sizes: { b: 'B', kb: 'KB', mb: 'MB', gb: 'GB' },
    },
  },
}

const urls = { index: '/admin/data-export', request: '/admin/data-export' }

function state(over: Partial<ExportState>): ExportState {
  return {
    id: 'e1',
    status: 'ready',
    requestedAt: '2026-12-10T10:00:00.000Z',
    requestedBy: 'admin@example.com',
    expiresAt: '2099-12-17T10:00:00.000Z',
    sizeBytes: 2048,
    failure: null,
    downloadUrl: '/admin/data-export/e1/download',
    deleteUrl: '/admin/data-export/e1',
    ...over,
  }
}

function render(exportState: ExportState | null) {
  return mount(Index, { props: { current: exportState, ttlDays: 7, urls }, global: { stubs: { ConfirmDialog: true } } })
}

beforeEach(() => {
  page.props = { translations, locale: 'en', workspaceDeletionBanner: null }
  post.mockClear()
  usePoll.mockClear()
  pollStart.mockClear()
  pollStop.mockClear()
})

describe('the data export page', () => {
  it('offers the export and what goes into it before the first request', async () => {
    const wrapper = render(null)

    expect(wrapper.find('[data-test="state-empty"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Contacts')
    expect(wrapper.text()).toContain('Available for 7 days.')

    await wrapper.find('[data-test="start"]').trigger('click')

    expect(post).toHaveBeenCalledWith('/admin/data-export', expect.anything())
  })

  it('shows progress without a second button while the export is built', () => {
    const wrapper = render(state({ status: 'building', downloadUrl: null, deleteUrl: null }))

    expect(wrapper.find('[data-test="state-building"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="start"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="retry"]').exists()).toBe(false)
  })

  it('reloads only the export state while it is built, and not once it is ready', () => {
    render(state({ status: 'queued', downloadUrl: null, deleteUrl: null }))

    expect(usePoll).toHaveBeenCalledWith(10_000, { only: ['current'] }, { autoStart: false })
    expect(pollStart).toHaveBeenCalledTimes(1)

    pollStart.mockClear()
    render(state({}))

    expect(pollStart).not.toHaveBeenCalled()
  })

  it('stops polling after a fixed time on the page', () => {
    vi.useFakeTimers()

    try {
      render(state({ status: 'building', downloadUrl: null, deleteUrl: null }))
      pollStop.mockClear()

      vi.advanceTimersByTime(2 * 60 * 60 * 1000)

      expect(pollStop).toHaveBeenCalled()
    } finally {
      vi.useRealTimers()
    }
  })

  it('shows the size, the expiry in UTC, who asked, and the download and delete actions when ready', () => {
    const wrapper = render(state({ sizeBytes: 5 * 1024 ** 2 }))

    expect(wrapper.find('[data-test="state-ready"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Size: 5 MB')
    expect(wrapper.text()).toContain('UTC')
    expect(wrapper.text()).toContain('admin@example.com')
    expect(wrapper.find('[data-test="download"]').text()).toContain('Download (5 MB)')
    expect(wrapper.find('[data-test="delete-file"]').exists()).toBe(true)
  })

  it('says why a workspace that is too large failed, and offers another try', () => {
    const wrapper = render(state({ status: 'failed', failure: 'size_limit', downloadUrl: null }))

    expect(wrapper.find('[data-test="state-failed"]').attributes('data-phase')).toBe('too_large')
    expect(wrapper.text()).toContain('Too large for one export.')
    expect(wrapper.find('[data-test="retry"]').exists()).toBe(true)
  })

  it('gives a generic reason for any other failure, never details', () => {
    const wrapper = render(state({ status: 'failed', failure: 'failed', downloadUrl: null }))

    expect(wrapper.text()).toContain('Something went wrong.')
    expect(wrapper.text()).not.toContain('Too large')
  })

  it('reminds of the scheduled deletion', () => {
    page.props = { ...page.props, workspaceDeletionBanner: { startsAt: '2026-12-12T10:00:00.000Z', requestedAt: '2026-12-11T10:00:00.000Z', requestedBy: 'Ann', cancelUrl: '/x', exportUrl: '/y' } }

    expect(render(null).find('[data-test="deletion-notice"]').text()).toContain('UTC')
  })
})
