<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Languages } from '@lucide/vue'
import { Badge } from '@fapost/ui/components/badge'
import { EmptyState } from '@fapost/ui/components/empty-state'
import { FormField } from '@fapost/ui/components/form-field'
import { Input } from '@fapost/ui/components/input'
import FormRenderer from '@shared/forms/FormRenderer.vue'
import { textIn } from '@shared/forms/localized'
import type { FormAnswers, FormSchema } from '@shared/forms/schema'
import { fill } from './editor'
import { filledCount, translatableTexts, withTranslation, type TranslatableText } from './translations'
import type { FormsTranslations, LanguageEntry } from './types'

/**
 * Every text of the form by field, with how many languages have it, and for the picked one an input per language.
 * It edits the editor's own schema through `update:schema`, so a translation is saved with everything else. The
 * preview shows the form in one translated language, as a contact reading that language sees it.
 */
const props = defineProps<{
    schema: FormSchema
    languages: LanguageEntry[]
    base: string
    maxTextLength: number
    disabled: boolean
    t: FormsTranslations
}>()

const emit = defineEmits<{ 'update:schema': [schema: FormSchema] }>()

const codes = computed(() => props.languages.map((language) => language.code))
const others = computed(() => props.languages.filter((language) => !language.isBase))
const texts = computed(() => translatableTexts(props.schema, props.base))

interface Group {
    fieldIndex: number
    title: string
    texts: TranslatableText[]
}

const groups = computed<Group[]>(() => {
    const byField = new Map<number, Group>()

    for (const text of texts.value) {
        let group = byField.get(text.fieldIndex)

        if (group === undefined) {
            const label = props.schema.fields[text.fieldIndex]?.label
            group = { fieldIndex: text.fieldIndex, title: textIn(label, props.base, props.base).trim() || props.t.fields.untitled, texts: [] }
            byField.set(text.fieldIndex, group)
        }

        group.texts.push(text)
    }

    return [...byField.values()]
})

const selectedKey = ref<string | null>(null)
const selected = computed(() => texts.value.find((text) => text.key === selectedKey.value) ?? null)

watch(texts, (list) => {
    if (selected.value === null) {
        selectedKey.value = list[0]?.key ?? null
    }
}, { immediate: true })

const previewLanguage = ref(others.value[0]?.code ?? props.base)
const previewAnswers = ref<FormAnswers>({})

function kindLabel(text: TranslatableText): string {
    if (text.kind === 'option') {
        return fill(props.t.translate.option, { n: (text.optionIndex ?? 0) + 1 })
    }

    return text.kind === 'label' ? props.t.translate.label : props.t.translate.placeholder
}

function progress(text: TranslatableText): string {
    return fill(props.t.translate.progress, { filled: filledCount(text.values, codes.value), total: codes.value.length })
}

function onInput(code: string, value: unknown): void {
    if (selected.value !== null) {
        emit('update:schema', withTranslation(props.schema, selected.value.key, code, String(value ?? ''), props.base))
    }
}
</script>

<template>
    <EmptyState v-if="texts.length === 0" :icon="Languages" :title="t.translate.empty" class="border-border rounded-xl border border-dashed p-8" />

    <div v-else class="grid gap-6 lg:grid-cols-[minmax(0,280px)_minmax(0,1fr)_minmax(0,360px)]">
        <nav class="flex flex-col gap-4" :aria-label="t.translate.title">
            <div v-for="group in groups" :key="group.fieldIndex" class="flex flex-col gap-1">
                <h3 class="text-muted-foreground truncate px-2 text-xs font-semibold">{{ group.title }}</h3>
                <button
                    v-for="text in group.texts"
                    :key="text.key"
                    type="button"
                    class="focus-visible:outline-ring flex items-center justify-between gap-2 rounded-lg border px-3 py-2 text-left text-sm outline-none focus-visible:outline-2"
                    :class="text.key === selectedKey ? 'border-primary bg-card' : 'hover:bg-card border-transparent'"
                    :aria-current="text.key === selectedKey ? 'true' : undefined"
                    @click="selectedKey = text.key"
                >
                    <span class="flex min-w-0 flex-col">
                        <span class="text-muted-foreground text-xs">{{ kindLabel(text) }}</span>
                        <span class="truncate">{{ text.values[base] || '—' }}</span>
                    </span>
                    <Badge :variant="filledCount(text.values, codes) === codes.length ? 'success' : 'neutral'">{{ progress(text) }}</Badge>
                </button>
            </div>
        </nav>

        <section v-if="selected" class="bg-card flex flex-col gap-4 rounded-xl border p-5" :aria-label="kindLabel(selected)">
            <div class="flex flex-col gap-1">
                <span class="text-muted-foreground text-xs">{{ t.translate.base }} ({{ base.toUpperCase() }}) · {{ kindLabel(selected) }}</span>
                <p class="text-sm whitespace-pre-wrap">{{ selected.values[base] || '—' }}</p>
            </div>

            <FormField v-for="language in others" :key="language.code" :id="`translation-${language.code}`" :label="language.code.toUpperCase()" v-slot="{ describedBy }">
                <Input
                    :id="`translation-${language.code}`"
                    :model-value="selected.values[language.code] ?? ''"
                    :maxlength="maxTextLength"
                    :disabled="disabled"
                    autocomplete="off"
                    :aria-describedby="describedBy"
                    @update:model-value="onInput(language.code, $event)"
                />
            </FormField>
        </section>

        <p v-else class="text-muted-foreground text-sm">{{ t.translate.pick }}</p>

        <aside class="flex flex-col gap-3 lg:sticky lg:top-5 lg:self-start" :aria-label="t.preview.title">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-sm font-semibold">{{ t.preview.title }}</h2>
                <div class="flex gap-1" role="group" :aria-label="t.preview.title">
                    <button
                        v-for="language in others"
                        :key="language.code"
                        type="button"
                        class="focus-visible:outline-ring rounded-md border px-2 py-0.5 text-xs outline-none focus-visible:outline-2"
                        :class="language.code === previewLanguage ? 'border-primary bg-card font-semibold' : 'border-transparent'"
                        :aria-pressed="language.code === previewLanguage"
                        @click="previewLanguage = language.code"
                    >{{ language.code.toUpperCase() }}</button>
                </div>
            </div>
            <!-- The contact's screen, not the console's: the renderer keeps its own light look in both themes. -->
            <div class="rounded-xl border border-gray-200 bg-white p-5 text-gray-900">
                <FormRenderer
                    v-model:answers="previewAnswers"
                    :fields="schema.fields"
                    :language="previewLanguage"
                    :base-language="base"
                    :select-placeholder="t.preview.select_placeholder"
                    id-prefix="translation-preview"
                />
            </div>
            <p class="text-muted-foreground text-[13px]">{{ t.preview.hint }}</p>
        </aside>
    </div>
</template>
