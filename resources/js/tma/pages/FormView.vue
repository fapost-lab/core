<script setup lang="ts">
import {computed, onMounted, onUnmounted, ref} from 'vue'
import {useRoute} from 'vue-router'
import {useTelegram} from '@tma/composables/useTelegram'
import {useForm} from '@tma/composables/useForm'
import FormRenderer from '@shared/forms/FormRenderer.vue'

const route = useRoute()
const telegram = useTelegram()
const formId = Array.isArray(route.params.formId) ? route.params.formId[0] : route.params.formId
const token = typeof route.query.token === 'string' && route.query.token !== '' ? route.query.token : null
const {
    definition,
    answers,
    loading,
    submitting,
    submitted,
    loadError,
    submitError,
    fieldErrors,
    isValid,
    load,
    submit,
} = useForm(formId, token)

const hasAttemptedSubmit = ref(false)

/** The server's messages per field, under the label the contact sees; an id the form has no field for keeps the id. */
const errorList = computed(() => Object.entries(fieldErrors.value).map(([id, messages]) => {
    const field = definition.value?.fields.find((candidate) => candidate.id === id)

    return { id, label: typeof field?.label === 'string' ? field.label : id, messages }
}))

const canSubmit = computed(() => !loading.value && !submitting.value && !submitted.value)

function hideMainButton() {
    telegram.hideMainButton()
}

onMounted(async () => {
    telegram.ready()
    telegram.expand()

    await load()

    if (loadError.value) {
        return
    }

    telegram.showMainButton('Submit', async () => {
        if (submitting.value) {
            return
        }

        hasAttemptedSubmit.value = true

        if (!isValid.value) {
            telegram.showAlert('Please fill in all required fields.')
            return
        }

        await submit()

        if (submitted.value) {
            telegram.close()
        } else if (loadError.value) {
            hideMainButton()
        }
    })
})

onUnmounted(() => {
    hideMainButton()
})
</script>

<template>
    <div class="min-h-screen bg-white p-4">
        <div v-if="loading" class="flex h-40 items-center justify-center">
            <span class="text-sm text-gray-400">Loading...</span>
        </div>

        <div v-else-if="loadError" class="mt-8 text-center text-sm text-red-500">
            {{ loadError }}
        </div>

        <div v-else-if="submitted" class="mt-8 text-center">
            <div class="mb-2 text-2xl">OK</div>
            <div class="text-sm text-gray-600">Submitted successfully</div>
        </div>

        <template v-else-if="definition">
            <!-- The server sends the texts already in the contact's language; a text still given as a map shows that language. -->
            <FormRenderer
                v-model:answers="answers"
                :fields="definition.fields"
                :language="definition.language ?? ''"
                :base-language="definition.language ?? ''"
                select-placeholder="Select..."
            />
            <div v-if="submitError" class="mt-4 text-sm text-red-500" role="alert">
                <p>{{ submitError }}</p>
                <ul v-if="errorList.length > 0" class="mt-1 list-disc pl-5">
                    <li v-for="item in errorList" :key="item.id">{{ item.label }}: {{ item.messages.join(' ') }}</li>
                </ul>
            </div>
            <p
                v-if="hasAttemptedSubmit && !isValid && canSubmit"
                class="mt-4 text-sm text-red-500"
            >
                Fill in all required fields to submit.
            </p>
        </template>
    </div>
</template>
