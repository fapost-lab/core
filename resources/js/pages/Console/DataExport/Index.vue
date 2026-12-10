<script lang="ts">
import { AppShell } from '@console/shell'

export default { layout: AppShell }
</script>

<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Head, router, useForm, usePage } from '@inertiajs/vue3'
import { CircleAlert, Download, LoaderCircle, PackageCheck } from '@lucide/vue'
import { Button } from '@fapost/ui/components/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@fapost/ui/components/card'
import { ConfirmDialog } from '@fapost/ui/components/confirm-dialog'
import { formatUtc, interpolate } from '@console/shell'
import { formatBytes, isPolling, phaseOf } from './export-state'
import type { DataExportPageProps, ExportState } from './types'

/**
 * Exporting the workspace's data: what goes into the archive, asking for one, and its state — building (the page asks
 * the server every 10 seconds), ready (download or delete the file), or failed. Asking and deleting the file work in a
 * stopped workspace as well; the server checks that the person is an administrator on every call.
 */
const POLL_MS = 10_000

const props = defineProps<{
  current: ExportState | null
  ttlDays: number
  urls: { index: string; status: string; request: string }
}>()

const page = usePage<DataExportPageProps>()
const t = computed(() => page.props.translations.console.data_export)
const common = computed(() => page.props.translations.console.form)
const deletion = computed(() => page.props.workspaceDeletionBanner ?? null)

const phase = computed(() => phaseOf(props.current))
const request = useForm({})
const remove = useForm({})
const confirmOpen = ref(false)

function start(): void {
  request.post(props.urls.request, { preserveScroll: true })
}

function download(): void {
  if (props.current?.downloadUrl) {
    // A plain navigation: the archive is a file response, not an Inertia page.
    window.location.assign(props.current.downloadUrl)
  }
}

function deleteFile(): void {
  if (props.current?.deleteUrl) {
    remove.delete(props.current.deleteUrl, { preserveScroll: true, onFinish: () => (confirmOpen.value = false) })
  }
}

let timer: ReturnType<typeof setTimeout> | null = null

function stopPolling(): void {
  if (timer !== null) {
    clearTimeout(timer)
    timer = null
  }
}

async function poll(): Promise<void> {
  timer = null

  try {
    const response = await fetch(props.urls.status, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
    const body = (await response.json()) as { export: ExportState | null }

    if (!isPolling(body.export)) {
      router.reload({ only: ['current'] })

      return
    }
  } catch {
    // A failed poll is tried again at the next tick.
  }

  schedule()
}

function schedule(): void {
  stopPolling()
  timer = setTimeout(() => void poll(), POLL_MS)
}

watch(
  () => isPolling(props.current),
  (polling) => (polling ? schedule() : stopPolling()),
  { immediate: true },
)

onBeforeUnmount(stopPolling)
</script>

<template>
  <Head :title="t.title" />

  <div class="flex w-full max-w-3xl flex-col gap-5">
    <div class="flex flex-col gap-1">
      <h1 class="font-display text-[28px] leading-tight font-semibold">{{ t.title }}</h1>
      <p class="text-muted-foreground text-sm">{{ t.description }}</p>
    </div>

    <div v-if="deletion" class="border-danger-border bg-danger text-danger-foreground rounded-md border p-4 text-sm" role="status" data-test="deletion-notice">
      {{ interpolate(t.deletion_notice, { time: formatUtc(deletion.startsAt, page.props.locale) }) }}
    </div>

    <Card v-if="phase === 'building'" data-test="state-building">
      <CardHeader>
        <CardTitle class="font-display flex items-center gap-2"><LoaderCircle class="size-5 animate-spin" aria-hidden="true" />{{ t.building_title }}</CardTitle>
        <CardDescription>{{ t.building }}</CardDescription>
      </CardHeader>
    </Card>

    <Card v-else-if="phase === 'ready' && current" data-test="state-ready">
      <CardHeader>
        <CardTitle class="font-display flex items-center gap-2"><PackageCheck class="size-5" aria-hidden="true" />{{ t.ready_title }}</CardTitle>
        <CardDescription>
          {{ interpolate(t.ready_size, { size: formatBytes(current.sizeBytes, t.sizes) }) }}
          <template v-if="current.expiresAt"> · {{ interpolate(t.ready_until, { time: formatUtc(current.expiresAt, page.props.locale) }) }}</template>
        </CardDescription>
      </CardHeader>
      <CardContent class="flex flex-col gap-4">
        <p class="text-muted-foreground text-sm">
          {{ interpolate(t.requested_by, { who: current.requestedBy, time: formatUtc(current.requestedAt, page.props.locale) }) }}
        </p>
        <div class="flex flex-wrap gap-2">
          <Button type="button" data-test="download" @click="download"><Download class="size-4" aria-hidden="true" />{{ interpolate(t.download, { size: formatBytes(current.sizeBytes, t.sizes) }) }}</Button>
          <Button type="button" variant="outline" :disabled="remove.processing" data-test="delete-file" @click="confirmOpen = true">
            {{ remove.processing ? t.deleting : t.delete_file }}
          </Button>
        </div>
      </CardContent>
    </Card>

    <Card v-else-if="phase === 'failed' || phase === 'too_large'" data-test="state-failed" :data-phase="phase">
      <CardHeader>
        <CardTitle class="font-display flex items-center gap-2"><CircleAlert class="size-5" aria-hidden="true" />{{ t.failed_title }}</CardTitle>
        <CardDescription>{{ phase === 'too_large' ? t.failed_size : t.failed }}</CardDescription>
      </CardHeader>
      <CardContent>
        <Button type="button" :disabled="request.processing" data-test="retry" @click="start">{{ request.processing ? t.starting : t.retry }}</Button>
      </CardContent>
    </Card>

    <Card v-if="phase === 'empty'" data-test="state-empty">
      <CardHeader>
        <CardTitle class="font-display">{{ t.what_title }}</CardTitle>
      </CardHeader>
      <CardContent class="flex flex-col gap-4 text-sm">
        <ul class="list-disc pl-5">
          <li v-for="item in t.what_items" :key="item">{{ item }}</li>
        </ul>
        <p class="font-semibold">{{ t.not_title }}</p>
        <ul class="list-disc pl-5">
          <li v-for="item in t.not_items" :key="item">{{ item }}</li>
        </ul>
        <p class="text-muted-foreground">{{ interpolate(t.note, { days: ttlDays }) }}</p>
        <div>
          <Button type="button" :disabled="request.processing" data-test="start" @click="start">{{ request.processing ? t.starting : t.start }}</Button>
        </div>
      </CardContent>
    </Card>

    <ConfirmDialog
      v-model:open="confirmOpen"
      :title="t.delete_confirm_title"
      :description="t.delete_confirm"
      :confirm-label="t.delete_file"
      :cancel-label="common.cancel"
      @confirm="deleteFile"
    />
  </div>
</template>
