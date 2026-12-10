<script setup lang="ts">
import {computed, onMounted, onUnmounted, ref} from 'vue'
import {useRoute} from 'vue-router'
import {useTelegram} from '@tma/composables/useTelegram'
import {useForm} from '@tma/composables/useForm'
import FormRenderer from '@shared/forms/FormRenderer.vue'
import FormResultCard from '@shared/forms/FormResultCard.vue'
import {tmaUploader} from '@tma/api/tmaUpload'

/**
 * The form screen of the Mini App. Its own words are only the retry button's label and the 401/429 notices, constants by
 * Telegram's language (`useForm`); every other text comes from the server in the contact's language (`useForm().texts`).
 * Before the first answer it shows a spinner, and when no answer carries texts it shows an icon with a retry button.
 */
const route = useRoute()
const telegram = useTelegram()
const formId = Array.isArray(route.params.formId) ? route.params.formId[0] : route.params.formId
const token = typeof route.query.token === 'string' && route.query.token !== '' ? route.query.token : null
const {
    definition,
    answers,
    text,
    texts,
    loading,
    submitting,
    submitted,
    closedReason,
    unavailable,
    retryButtonLabel,
    notice,
    noticeText,
    submitFailure,
    fieldErrors,
    isValid,
    load,
    submit,
} = useForm(formId, token, telegram.languageCode)

const hasAttemptedSubmit = ref(false)
const uploader = token === null ? undefined : tmaUploader(formId, token)
/** A file is still being uploaded: sending now would leave it out of the answers. */
const uploading = ref(false)

/** The server's messages per field, under the label the contact sees; an id the form has no field for keeps the id. */
const errorList = computed(() => Object.entries(fieldErrors.value).map(([id, messages]) => {
    const field = definition.value?.fields.find((candidate) => candidate.id === id)

    return { id, label: typeof field?.label === 'string' ? field.label : id, messages }
}))

const canSubmit = computed(() => !loading.value && !submitting.value && !submitted.value)

function hideMainButton() {
    telegram.hideMainButton()
}

function showMainButton() {
    telegram.showMainButton(text('submit'), async () => {
        if (submitting.value) {
            return
        }

        hasAttemptedSubmit.value = true

        if (uploading.value) {
            telegram.showAlert(text('upload_in_progress'))
            return
        }

        if (!isValid.value) {
            telegram.showAlert(text('required_missing'))
            return
        }

        await submit()

        if (submitted.value) {
            telegram.close()
        } else if (closedReason.value || notice.value === 'reopen') {
            hideMainButton()
        }
    })
}

async function open() {
    hideMainButton()
    await load()

    if (definition.value && !closedReason.value && !unavailable.value) {
        showMainButton()
    }
}

onMounted(async () => {
    telegram.ready()
    telegram.expand()

    await open()
})

onUnmounted(() => {
    hideMainButton()
})
</script>

<template>
    <div class="min-h-screen bg-white p-4">
        <div v-if="loading" class="flex h-40 items-center justify-center" role="status" aria-busy="true">
            <span class="h-8 w-8 animate-spin rounded-full border-2 border-gray-200 border-t-gray-500"></span>
        </div>

        <p v-else-if="notice === 'reopen'" class="mt-16 text-center text-gray-600" role="alert">{{ noticeText }}</p>

        <div v-else-if="unavailable" class="mt-16 flex flex-col items-center gap-6 text-gray-400" role="alert">
            <svg class="h-12 w-12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M2 8.8a15 15 0 0 1 20 0M5 12.5a10 10 0 0 1 14 0M8.5 16a5 5 0 0 1 7 0M12 20h.01M3 3l18 18" />
            </svg>
            <p v-if="noticeText" class="text-center text-sm text-gray-600">{{ noticeText }}</p>
            <button type="button" :aria-label="retryButtonLabel" class="rounded-full border border-gray-200 p-3 text-gray-600 active:bg-gray-100" @click="open">
                <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M21 12a9 9 0 1 1-3-6.7M21 4v5h-5" />
                </svg>
            </button>
        </div>

        <FormResultCard
            v-else-if="closedReason"
            class="mt-8 text-gray-800"
            :title="text(`${closedReason}_title`)"
            :body="text(`${closedReason}_body`)"
        />

        <FormResultCard
            v-else-if="submitted"
            class="mt-8 text-gray-800"
            :title="text('submitted_title')"
            :body="text('submitted_body')"
        />

        <div v-else-if="definition" role="group" :aria-label="definition.title || text('title')">
            <!-- The server sends the texts already in the contact's language; a text still given as a map shows that language. -->
            <FormRenderer
                v-model:answers="answers"
                :fields="definition.fields"
                :accept="definition.accept"
                :language="definition.language ?? ''"
                :base-language="definition.language ?? ''"
                :select-placeholder="text('select_placeholder')"
                :texts="texts"
                :uploader="uploader"
                @update:busy="uploading = $event"
            />
            <div v-if="submitFailure" class="mt-4 text-sm text-red-500" role="alert">
                <p>{{ text(submitFailure) }}</p>
                <ul v-if="errorList.length > 0" class="mt-1 list-disc pl-5">
                    <li v-for="item in errorList" :key="item.id">{{ item.label }}: {{ item.messages.join(' ') }}</li>
                </ul>
            </div>
            <p v-if="notice === 'throttled'" class="mt-4 text-sm text-red-500" role="alert">{{ noticeText }}</p>
            <p
                v-if="hasAttemptedSubmit && !isValid && canSubmit"
                class="mt-4 text-sm text-red-500"
            >
                {{ text('required_missing') }}
            </p>
        </div>
    </div>
</template>
