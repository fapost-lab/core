<script setup lang="ts">
import { computed, provide, ref, watch } from 'vue'
import { Head, useForm, usePage, type InertiaForm } from '@inertiajs/vue3'
import { ArrowLeft, Download } from '@lucide/vue'
import { Badge } from '@fapost/ui/components/badge'
import { Button } from '@fapost/ui/components/button'
import { Input } from '@fapost/ui/components/input'
import { Toaster } from '@fapost/ui/components/sonner'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@fapost/ui/components/tabs'
import { KIT_MESSAGES } from '@fapost/ui/lib/messages'
import FormRenderer from '@shared/forms/FormRenderer.vue'
import type { FormAnswers, FormFieldSchema, FormSchema } from '@shared/forms/schema'
import { useIsDark } from '@shared/theme/useIsDark'
import { addField, fill, moveField, removeField, replaceField } from './editor'
import { clientIssues, firstFieldOf, messageAt, serverIssues } from './errors'
import FieldList from './FieldList.vue'
import FieldSettings from './FieldSettings.vue'
import { useFlashToasts } from './flash'
import { applySaved, stateFrom, type EditorState } from './state'
import TranslationsPanel from './TranslationsPanel.vue'
import type { FormEditorProps, FormRecord, FormsTranslations } from './types'

/**
 * The schema editor of a form, the builder app's second page: the fields on the left, the settings of the picked one
 * in the middle and a live preview with the contact's renderer on the right; texts are edited in the base language and
 * translated on their own tab. Saving sends the name, the schema and the version it was read at. The server has the
 * last word on the schema: the client's own check only marks what it would refuse.
 */
const props = defineProps<FormEditorProps>()

const page = usePage<{ translations: { builder: { forms: FormsTranslations } } }>()
const t = computed(() => page.props.translations.builder.forms)
const isDark = useIsDark()

provide(KIT_MESSAGES, () => ({ close: t.value.close }))

const base = computed(() => props.languages.find((language) => language.isBase)?.code ?? props.languages[0]?.code ?? 'en')
const multilingual = computed(() => props.languages.length > 1)

/** The schema's free-form validation values are not form data to Inertia's types, though they travel as JSON. */
const form = useForm(stateFrom(props.form, base.value) as never) as unknown as InertiaForm<EditorState>

const tab = ref<'fields' | 'translations'>('fields')
const selectedId = ref<string | null>(form.schema.fields[0]?.id ?? null)
const previewAnswers = ref<FormAnswers>({})

const issues = computed(() => [
    ...serverIssues(form.errors),
    ...clientIssues(form.schema, props.fieldTypes, props.rules.idPattern, props.schemaErrors),
])

const selectedIndex = computed(() => form.schema.fields.findIndex((field) => field.id === selectedId.value))
const selectedField = computed<FormFieldSchema | null>(() => form.schema.fields[selectedIndex.value] ?? null)
const listMessage = computed(() => (form.schema.fields.length > 0 ? messageAt(issues.value, null) : undefined))

function setSchema(schema: FormSchema): void {
    form.schema = schema
}

function onAdd(descriptor: Parameters<typeof addField>[1]): void {
    const added = addField(form.schema, descriptor, base.value)

    setSchema(added.schema)
    selectedId.value = added.id
}

function onRemove(index: number): void {
    const next = removeField(form.schema, index)

    setSchema(next)
    selectedId.value = next.fields[Math.min(index, next.fields.length - 1)]?.id ?? null
}

function onUpdateField(field: FormFieldSchema): void {
    setSchema(replaceField(form.schema, selectedIndex.value, field))
}

function save(): void {
    form.put(props.urls.save, {
        preserveScroll: true,
        onSuccess: () => {
            applySaved(form, page.props.form as unknown as FormRecord, base.value)
            form.defaults()
            form.clearErrors()

            if (!form.schema.fields.some((field) => field.id === selectedId.value)) {
                selectedId.value = form.schema.fields[0]?.id ?? null
            }
        },
    })
}

/** An edit makes the server's messages about the schema stale; the version message stays until a save settles it. */
watch(() => form.schema, () => {
    const stale = Object.keys(form.errors).filter((key) => key.startsWith('schema'))

    if (stale.length > 0) {
        form.clearErrors(...(stale as Parameters<typeof form.clearErrors>))
    }
}, { deep: true })

/** A refusal that names a field opens it. */
watch(() => form.errors, (errors) => {
    const index = firstFieldOf(serverIssues(errors))
    const field = index === null ? undefined : form.schema.fields[index]

    if (field !== undefined) {
        tab.value = 'fields'
        selectedId.value = field.id
    }
})

useFlashToasts()
</script>

<template>
    <Head :title="form.name || t.title" />

    <div class="bg-background text-foreground min-h-dvh">
        <div class="mx-auto flex w-full max-w-[1440px] flex-col gap-5 px-4 py-5 sm:px-6">
            <header class="flex flex-wrap items-start gap-3">
                <Button as-child variant="ghost" size="sm">
                    <a :href="urls.back">
                        <ArrowLeft aria-hidden="true" />
                        {{ t.back }}
                    </a>
                </Button>

                <div class="flex min-w-[220px] flex-1 flex-col gap-1">
                    <Input
                        v-model="form.name"
                        :aria-label="t.name"
                        :aria-invalid="form.errors.name !== undefined"
                        :disabled="readOnly"
                        maxlength="255"
                        autocomplete="off"
                        class="font-display max-w-md text-lg font-semibold"
                    />
                    <p v-if="form.errors.name" role="alert" class="text-destructive text-[12.5px]">{{ form.errors.name }}</p>
                </div>

                <div class="flex flex-col items-end gap-2">
                    <p v-if="form.errors.version" role="alert" class="border-destructive/40 text-destructive max-w-sm rounded-lg border px-3 py-2 text-[13px]">{{ form.errors.version }}</p>

                    <div class="flex items-center gap-3">
                        <Badge variant="neutral">{{ fill(t.version, { version: form.version }) }}</Badge>
                        <Button v-if="can.exportAnswers" as-child variant="outline" size="sm">
                            <a :href="urls.answers" download>
                                <Download aria-hidden="true" />
                                {{ t.download_answers }}
                            </a>
                        </Button>
                        <Button v-if="!readOnly" type="button" :disabled="form.processing" @click="save">
                            {{ form.processing ? t.saving : t.save }}
                        </Button>
                    </div>
                </div>
            </header>

            <p v-if="readOnly" class="text-muted-foreground text-sm">{{ t.read_only }}</p>

            <Tabs v-model="tab">
                <TabsList v-if="multilingual" class="border-border flex gap-5 border-b">
                    <TabsTrigger value="fields">{{ t.tabs.fields }}</TabsTrigger>
                    <TabsTrigger value="translations">{{ t.tabs.translations }}</TabsTrigger>
                </TabsList>

                <TabsContent value="fields">
                    <div class="grid gap-6 lg:grid-cols-[minmax(0,280px)_minmax(0,1fr)_minmax(0,360px)]">
                        <div class="flex flex-col gap-2">
                            <FieldList
                                :fields="form.schema.fields"
                                :field-types="fieldTypes"
                                :selected-id="selectedId"
                                :issues="issues"
                                :base="base"
                                :max-fields="rules.maxFields"
                                :disabled="readOnly"
                                :t="t"
                                @select="selectedId = $event"
                                @add="onAdd"
                                @move="(index, direction) => setSchema(moveField(form.schema, index, direction))"
                                @remove="onRemove"
                            />
                            <p v-if="listMessage" role="alert" class="text-destructive text-[12.5px]">{{ listMessage }}</p>
                        </div>

                        <div class="bg-card rounded-xl border p-5">
                            <FieldSettings
                                v-if="selectedField"
                                :key="selectedField.id"
                                :field="selectedField"
                                :index="selectedIndex"
                                :field-types="fieldTypes"
                                :issues="issues"
                                :base="base"
                                :rules="rules"
                                :type-groups="typeGroups"
                                :disabled="readOnly"
                                :t="t"
                                @update:field="onUpdateField"
                            />
                            <p v-else class="text-muted-foreground text-sm">{{ t.settings.pick }}</p>
                        </div>

                        <aside class="flex flex-col gap-3 lg:sticky lg:top-5 lg:self-start" :aria-label="t.preview.title">
                            <h2 class="text-sm font-semibold">{{ t.preview.title }}</h2>
                            <!-- The contact's screen, not the console's: the renderer keeps its own light look in both themes. -->
                            <div class="rounded-xl border border-gray-200 bg-white p-5 text-gray-900">
                                <FormRenderer
                                    v-model:answers="previewAnswers"
                                    :fields="form.schema.fields"
                                    :language="base"
                                    :base-language="base"
                                    :select-placeholder="t.preview.select_placeholder"
                                    :texts="{ upload_choose: t.preview.choose_file }"
                                    id-prefix="preview"
                                />
                            </div>
                            <p class="text-muted-foreground text-[13px]">{{ t.preview.hint }}</p>
                        </aside>
                    </div>
                </TabsContent>

                <TabsContent v-if="multilingual" value="translations">
                    <TranslationsPanel
                        :schema="form.schema"
                        :languages="languages"
                        :base="base"
                        :max-text-length="rules.maxTextLength"
                        :disabled="readOnly"
                        :t="t"
                        @update:schema="setSchema"
                    />
                </TabsContent>
            </Tabs>
        </div>

        <Toaster :theme="isDark ? 'dark' : 'light'" position="bottom-right" close-button />
    </div>
</template>
