<script setup lang="ts">
import { computed, ref } from 'vue'
import FormRenderer from '@shared/forms/FormRenderer.vue'
import type { FormAnswers } from '@shared/forms/schema'
import { initialAnswers, requiredAnswered } from '@shared/forms/answers'
import FormResultCard from '@shared/forms/FormResultCard.vue'
import type { ClosedReason } from '@shared/forms/refusal'
import { submitHostedForm, type HostedFormPayload } from './hostedForm'
import { hostedUploader } from './hostedUpload'

/**
 * The hosted form page a contact opens from a link outside Telegram. The server sends the fields and every text already
 * in the contact's language; the page keeps the form on a refused answer the contact can fix, and replaces it by a
 * message when the form cannot be answered any more.
 */
const props = defineProps<{ payload: HostedFormPayload }>()

const answers = ref<FormAnswers>(initialAnswers(props.payload.fields))
const uploader = hostedUploader(props.payload.uploadUrl, props.payload.token)
/** A file is still being uploaded: sending now would leave it out of the answers. */
const uploading = ref(false)
const sending = ref(false)
const submitted = ref(false)
const closed = ref<ClosedReason | null>(null)
const attempted = ref(false)
const failure = ref<'busy' | 'error' | null>(null)
const fieldErrors = ref<Record<string, string[]>>({})

const text = (slot: string): string => props.payload.texts[slot] ?? ''
const complete = computed(() => requiredAnswered(props.payload.fields, answers.value))
const missingRequired = computed(() => attempted.value && !complete.value)

/** The server's messages per field, under the label the contact sees; an id the form has no field for keeps the id. */
const errorList = computed(() => Object.entries(fieldErrors.value).map(([id, messages]) => {
    const field = props.payload.fields.find((candidate) => candidate.id === id)

    return { id, label: typeof field?.label === 'string' ? field.label : id, messages }
}))

const failureText = computed(() => (failure.value === null ? '' : text(failure.value)))

async function submit(): Promise<void> {
    if (sending.value) {
        return
    }

    attempted.value = true

    if (!complete.value) {
        return
    }

    sending.value = true
    failure.value = null
    fieldErrors.value = {}

    const result = await submitHostedForm(props.payload.submitUrl, props.payload.token, answers.value)

    sending.value = false

    switch (result.kind) {
        case 'accepted':
            submitted.value = true
            break
        case 'invalid':
            fieldErrors.value = result.errors

            // A refusal with no message per field still has to tell the contact that something was not taken.
            if (Object.keys(result.errors).length === 0) {
                failure.value = 'error'
            }

            break
        case 'closed':
            closed.value = result.reason
            break
        default:
            failure.value = result.kind
    }
}
</script>

<template>
    <FormResultCard
        v-if="submitted"
        class="rounded-xl border border-border bg-card p-6 text-card-foreground shadow-sm sm:p-8"
        :title="text('submitted_title')"
        :body="text('submitted_body')"
    />

    <FormResultCard
        v-else-if="closed"
        class="rounded-xl border border-border bg-card p-6 text-card-foreground shadow-sm sm:p-8"
        :title="text(`${closed}_title`)"
        :body="text(`${closed}_body`)"
    />

    <form
        v-else
        :aria-label="text('title')"
        class="flex flex-col gap-6 rounded-xl border border-border bg-card p-6 text-card-foreground shadow-sm sm:p-8"
        novalidate
        @submit.prevent="submit"
    >
        <FormRenderer
            v-model:answers="answers"
            :fields="payload.fields"
            :accept="payload.accept"
            :language="payload.language"
            :base-language="payload.language"
            :select-placeholder="text('select_placeholder')"
            :texts="payload.texts"
            :uploader="uploader"
            @update:busy="uploading = $event"
        />

        <div v-if="failure" class="text-sm text-destructive" role="alert">
            <p>{{ failureText }}</p>
        </div>
        <div v-else-if="errorList.length > 0" class="text-sm text-destructive" role="alert">
            <p>{{ text('fix_answers') }}</p>
            <ul class="mt-1 list-disc pl-5">
                <li v-for="item in errorList" :key="item.id">{{ item.label }}: {{ item.messages.join(' ') }}</li>
            </ul>
        </div>
        <p v-else-if="uploading" class="text-sm text-muted-foreground" role="status">
            {{ text('upload_in_progress') }}
        </p>
        <p v-else-if="missingRequired" class="text-sm text-destructive" role="alert">
            {{ text('required_missing') }}
        </p>

        <button
            type="submit"
            class="w-full rounded-lg bg-primary px-4 py-3 text-base font-medium text-primary-foreground transition-colors hover:bg-primary-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring disabled:cursor-not-allowed disabled:opacity-60"
            :disabled="sending || uploading"
        >
            {{ sending ? text('sending') : text('submit') }}
        </button>
    </form>
</template>
