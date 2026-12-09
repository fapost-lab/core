<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { DEFAULT_FILE_TYPE_GROUPS, FILE_TYPE_GROUPS } from '../schema'
import type { FileUploader } from '../upload'

/**
 * A field answered by files. Each file is sent to the server the moment it is picked, and the answer is the list of
 * the handles the server gave back, so a form is submitted with the files already stored. Taking a file off the list
 * only forgets its handle here; the server clears what the form never claimed. The limits checked here (count, size)
 * are a convenience: the server checks them all again, and its message wins.
 */
const props = withDefaults(defineProps<{
    id: string
    /** The field's id in the schema, which the server names the upload by. */
    fieldId: string
    /** The file type groups the author accepts; none means images and documents. */
    groups?: string[]
    maxFiles?: number
    maxSizeMb?: number
    /** Sends a file; without one (the editor's preview) nothing can be picked. */
    uploader?: FileUploader
    /** The handles of the files uploaded so far; the list shown is kept here, so this only mirrors it. */
    value?: string[]
    /** The page's texts by slot: `upload_choose`, `upload_remove`, `upload_failed`, `upload_too_large`, `upload_too_many`. */
    texts?: Record<string, string>
}>(), { groups: () => [], value: () => [], texts: () => ({}) })

const emit = defineEmits<{
    'update:value': [value: string[]]
    /** Whether a file is still being sent. */
    'update:busy': [busy: boolean]
}>()

interface Entry {
    key: number
    name: string
    size: number
    state: 'uploading' | 'done' | 'failed'
    handle: string | null
    progress: number
    error: string | null
}

const entries = ref<Entry[]>([])
const message = ref('')
const input = ref<HTMLInputElement | null>(null)
let nextKey = 0

const text = (slot: string): string => props.texts[slot] ?? ''
const accept = computed(() => (props.groups.length > 0 ? props.groups : DEFAULT_FILE_TYPE_GROUPS)
    .flatMap((group) => FILE_TYPE_GROUPS[group] ?? [])
    .join(','))
const multiple = computed(() => props.maxFiles === undefined || props.maxFiles > 1)
const busy = computed(() => entries.value.some((entry) => entry.state === 'uploading'))

watch(busy, (value) => emit('update:busy', value))

function publish(): void {
    emit('update:value', entries.value.flatMap((entry) => (entry.state === 'done' && entry.handle !== null ? [entry.handle] : [])))
}

function remove(entry: Entry): void {
    entries.value = entries.value.filter((candidate) => candidate.key !== entry.key)
    message.value = ''
    publish()
}

async function send(entry: Entry, file: File): Promise<void> {
    const uploader = props.uploader

    if (uploader === undefined) {
        return
    }

    const outcome = await uploader(props.fieldId, file, (fraction) => {
        entry.progress = fraction
    })

    // A file taken off the list while it was being sent is not the answer any more.
    if (!entries.value.some((candidate) => candidate.key === entry.key)) {
        return
    }

    if (outcome.ok) {
        entry.state = 'done'
        entry.handle = outcome.file.handle
        entry.progress = 1
    } else {
        entry.state = 'failed'
        entry.error = outcome.message ?? text('upload_failed')
    }

    publish()
}

function onChange(event: Event): void {
    const target = event.target as HTMLInputElement
    const files = Array.from(target.files ?? [])

    target.value = ''
    message.value = ''

    if (props.maxFiles === 1 && files.length > 0) {
        entries.value = []
        publish()
    }

    for (const file of files) {
        const kept = entries.value.filter((entry) => entry.state !== 'failed').length

        if (props.maxFiles !== undefined && kept >= props.maxFiles) {
            message.value = text('upload_too_many')
            break
        }

        if (props.maxSizeMb !== undefined && file.size > props.maxSizeMb * 1024 * 1024) {
            message.value = text('upload_too_large')
            continue
        }

        entries.value.push({ key: nextKey++, name: file.name, size: file.size, state: 'uploading', handle: null, progress: 0, error: null })
        // The entry as the list holds it, reactive, so progress redraws the list.
        void send(entries.value[entries.value.length - 1], file)
    }
}
</script>

<template>
    <div class="flex flex-col gap-2">
        <input
            :id="id"
            ref="input"
            type="file"
            class="sr-only"
            :accept="accept"
            :multiple="multiple"
            :disabled="uploader === undefined"
            @change="onChange"
        />
        <button
            type="button"
            class="w-full rounded-xl border border-dashed border-gray-300 bg-white px-4 py-3 text-base text-gray-700 active:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60"
            :disabled="uploader === undefined"
            @click="input?.click()"
        >
            {{ text('upload_choose') }}
        </button>

        <ul v-if="entries.length > 0" class="flex flex-col gap-2">
            <li v-for="entry in entries" :key="entry.key" class="rounded-xl border border-gray-200 px-3 py-2 text-sm text-gray-800">
                <div class="flex items-center justify-between gap-3">
                    <span class="truncate">{{ entry.name }}</span>
                    <button type="button" class="shrink-0 text-gray-500 underline" @click="remove(entry)">{{ text('upload_remove') }}</button>
                </div>
                <div
                    v-if="entry.state === 'uploading'"
                    class="mt-2 h-1.5 overflow-hidden rounded-full bg-gray-100"
                    role="progressbar"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    :aria-valuenow="Math.round(entry.progress * 100)"
                    :aria-label="entry.name"
                >
                    <div class="h-full bg-blue-500" :style="{ width: `${Math.round(entry.progress * 100)}%` }"></div>
                </div>
                <p v-else-if="entry.state === 'failed'" class="mt-1 text-red-500" role="alert">{{ entry.error }}</p>
            </li>
        </ul>

        <p v-if="message" class="text-sm text-red-500" role="alert">{{ message }}</p>
    </div>
</template>
