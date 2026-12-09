<script setup lang="ts">
/**
 * Config panel of `form`. Picks one of the assistant's forms, edits the message that carries it and the wait, saves
 * the answers to a variable and maps the form's fields to profile fields. The generic schema renderer cannot offer the
 * picker or the per-field mapping, so this core override owns them.
 *
 * The mapping is stored as `contact_mapping: {"<form field id>": "contact.<key>" | "contact.<group>.<key>"}`; the
 * panel shows the target without its `contact.` prefix.
 */
import {computed, ref, watch} from 'vue'
import {useInsertAtCursor} from '@builder/composables/useInsertAtCursor'
import {useKnownGroups} from '@builder/composables/useKnownGroups'
import {useTranslations} from '@builder/composables/useTranslations'
import {useBuilderStore} from '@builder/store/builderStore'
import VariablePicker from '../VariablePicker.vue'
import AccordionSection from '../AccordionSection.vue'
import VariableStorageEditor from '@builder/components/editor/variables/VariableStorageEditor.vue'
import {compileVariable, decodeStoredVariable} from '@builder/utils/variableCompiler'
import type {AvailableFormField, Variable} from '@builder/dto/types'

/** Mirrors FormNodeHandler::MIN_TTL_SECONDS / MAX_TTL_SECONDS. */
const MIN_TTL = 60
const MAX_TTL = 2592000

const CONTACT_PREFIX = 'contact.'
/** The profile field as typed: `name` or `group.name`. Mirrors the handler's check of the stored `contact.` path. */
const PROFILE_TARGET = /^[A-Za-z0-9_]+(\.[A-Za-z0-9_]+)?$/

const ANSWER_TYPES = [{value: 'json', label: 'JSON / object'}]

const props = defineProps({
    node:   {type: Object as () => Record<string, unknown>, required: true},
    schema: {type: Object as () => Record<string, unknown>, default: () => ({})},
})

const emit = defineEmits(['update:config'])
const {t} = useTranslations()
const builderStore = useBuilderStore()
const knownGroups = useKnownGroups()

const config = computed((): Record<string, unknown> => (props.node.config as Record<string, unknown>) ?? {})
const baseLanguage = computed(() => builderStore.contentBaseLanguage)

function update(patch: Record<string, unknown>) {
    emit('update:config', patch)
}

// ── Form ─────────────────────────────────────────────────────────────────────

const forms = computed(() => builderStore.availableForms)
const selectedId = computed(() => (typeof config.value.form_id === 'string' ? config.value.form_id : ''))
const selectedForm = computed(() => forms.value.find((form) => form.id === selectedId.value) ?? null)
// A stored id that is not one of the assistant's forms is flagged and kept: only the author's pick replaces it.
// A file field never maps to a contact attribute (the publish check refuses it), so it is not offered.
const mappableFields = computed(() => (selectedForm.value?.fields ?? []).filter((field) => field.type !== 'file'))

const isMissing = computed(() => selectedId.value !== '' && selectedForm.value === null)

function onPickForm(event: Event) {
    const id = (event.target as HTMLSelectElement).value
    if (id === '' || id === selectedId.value) return
    // The mapping belongs to one form's field ids.
    update({form_id: id, contact_mapping: undefined})
}

// ── Message ──────────────────────────────────────────────────────────────────

/** A translated value is edited in the Content tab; here it is shown read-only. */
function isTranslated(value: unknown): boolean {
    return value !== null && typeof value === 'object'
}

function plain(value: unknown): string {
    if (typeof value === 'string') return value
    if (isTranslated(value)) {
        const map = value as Record<string, unknown>
        const base = map[baseLanguage.value]
        if (typeof base === 'string') return base
        return String(Object.values(map).find((text) => typeof text === 'string' && text !== '') ?? '')
    }
    return ''
}

const textRef = ref<HTMLTextAreaElement | null>(null)
const insertText = useInsertAtCursor(textRef, (next) => update({text: next}))
const buttonLabelRef = ref<HTMLInputElement | null>(null)
const insertButtonLabel = useInsertAtCursor(buttonLabelRef, (next) => update({button_label: next}))

// ── Waiting ──────────────────────────────────────────────────────────────────

function updateTtl(raw: string) {
    const n = Number(raw)
    if (raw.trim() === '' || Number.isNaN(n)) return
    update({ttl_seconds: Math.min(MAX_TTL, Math.max(MIN_TTL, Math.round(n)))})
}

// ── Answers ──────────────────────────────────────────────────────────────────

function decodeSaveTo(): Variable | null {
    const raw = config.value.save_to
    return raw !== null && typeof raw === 'object' && !Array.isArray(raw)
        ? decodeStoredVariable(raw as Record<string, unknown>, 'json')
        : null
}

const answerVariable = ref<Variable | null>(decodeSaveTo())

watch(() => props.node.id, () => {
    answerVariable.value = decodeSaveTo()
})

function onAnswerVariableUpdate(next: Variable) {
    answerVariable.value = next
    const name = next.name.trim()
    // The answers always go to a json session variable, whatever the editor holds.
    update({save_to: name === '' ? undefined : compileVariable({...next, name, storage: 'session', type: 'json', group: null, isList: false})})
}

// ── Profile fields ───────────────────────────────────────────────────────────

const mapping = computed((): Record<string, unknown> => {
    const raw = config.value.contact_mapping
    return raw !== null && typeof raw === 'object' && !Array.isArray(raw) ? (raw as Record<string, unknown>) : {}
})

// A node added before `form@2` stores the mapping but never applies it.
const mappingIgnored = computed(() => typeof props.node.version === 'number' && props.node.version < 2)

function labelOf(field: AvailableFormField): string {
    const text = plain(field.label)
    return text !== '' ? text : field.id
}

function targetOf(fieldId: string): string {
    const value = mapping.value[fieldId]
    if (typeof value !== 'string') return ''
    return value.startsWith(CONTACT_PREFIX) ? value.slice(CONTACT_PREFIX.length) : value
}

function isInvalidTarget(fieldId: string): boolean {
    const target = targetOf(fieldId)
    return target !== '' && !PROFILE_TARGET.test(target)
}

const staleKeys = computed(() => {
    const known = new Set(mappableFields.value.map((field) => field.id))
    return Object.keys(mapping.value).filter((key) => !known.has(key))
})

function emitMapping(next: Record<string, unknown>) {
    update({contact_mapping: Object.keys(next).length > 0 ? next : undefined})
}

/** The author may type the prefix the panel hides (`contact.email`, even `contact.contact.email`): none is ever stored twice. */
function withoutPrefix(raw: string): string {
    let target = raw.trim()
    while (target.startsWith(CONTACT_PREFIX)) target = target.slice(CONTACT_PREFIX.length).trim()
    return target
}

function setTarget(fieldId: string, raw: string) {
    const target = withoutPrefix(raw)
    const next = {...mapping.value}
    if (target === '') {
        delete next[fieldId]
    } else {
        next[fieldId] = CONTACT_PREFIX + target
    }
    emitMapping(next)
}

function removeKey(fieldId: string) {
    const next = {...mapping.value}
    delete next[fieldId]
    emitMapping(next)
}
</script>

<template>
    <div class="accordion">
        <AccordionSection :title="t('nodes.form.section_form')" default-open>
            <div class="config-field">
                <div class="field-label">{{ t('nodes.form.pick_form') }}</div>
                <select class="field-input" data-test="form-select" :value="selectedId" @change="onPickForm">
                    <option value="" disabled>{{ t('nodes.form.choose') }}</option>
                    <option v-if="isMissing" :value="selectedId" disabled>{{ t('nodes.form.unavailable_option') }}</option>
                    <option v-for="form in forms" :key="form.id" :value="form.id">{{ form.name }} (v{{ form.version }})</option>
                </select>
                <p v-if="forms.length === 0" class="field-help" data-test="forms-none">{{ t('nodes.form.none') }}</p>
                <p v-if="isMissing" class="field-help form-config-warn" data-test="form-missing">{{ t('nodes.form.missing') }}</p>
                <p v-else class="field-help">{{ t('nodes.form.pick_help') }}</p>
            </div>
        </AccordionSection>

        <AccordionSection :title="t('nodes.form.section_message')" default-open>
            <div class="config-field">
                <div class="field-label field-label--row">
                    {{ t('nodes.form.text') }}
                    <VariablePicker @select="insertText" />
                </div>
                <textarea
                    ref="textRef"
                    class="field-input"
                    data-test="form-text"
                    rows="4"
                    :disabled="isTranslated(config.text)"
                    :value="plain(config.text)"
                    @input="update({text: ($event.target as HTMLTextAreaElement).value})"
                />
                <p class="field-help">{{ t('nodes.form.text_help') }}</p>
                <p v-if="isTranslated(config.text)" class="field-help">{{ t('nodes.form.translated_in_content') }}</p>
            </div>
            <div class="config-field">
                <div class="field-label field-label--row">
                    {{ t('nodes.form.button_label') }}
                    <VariablePicker @select="insertButtonLabel" />
                </div>
                <input
                    ref="buttonLabelRef"
                    class="field-input"
                    data-test="form-button-label"
                    :disabled="isTranslated(config.button_label)"
                    :value="plain(config.button_label)"
                    @input="update({button_label: ($event.target as HTMLInputElement).value})"
                >
                <p v-if="isTranslated(config.button_label)" class="field-help">{{ t('nodes.form.translated_in_content') }}</p>
            </div>
        </AccordionSection>

        <AccordionSection :title="t('nodes.form.section_wait')" default-open>
            <div class="config-field">
                <div class="field-label">{{ t('nodes.form.ttl_seconds') }}</div>
                <input
                    class="field-input"
                    data-test="form-ttl"
                    type="number"
                    :min="MIN_TTL"
                    :max="MAX_TTL"
                    :value="(config.ttl_seconds as number | string | undefined) ?? ''"
                    @change="updateTtl(($event.target as HTMLInputElement).value)"
                >
                <p class="field-help">{{ t('nodes.form.ttl_seconds_help') }}</p>
            </div>
        </AccordionSection>

        <AccordionSection :title="t('nodes.form.section_answers')" default-open>
            <div class="config-field">
                <div class="field-label">{{ t('nodes.form.save_to') }}</div>
                <VariableStorageEditor
                    :model-value="answerVariable"
                    :type-options="ANSWER_TYPES"
                    :known-groups="knownGroups"
                    :owner-node-id="String(props.node.id)"
                    :show-storage="false"
                    :show-type="false"
                    :show-group="false"
                    type-display="JSON / object"
                    @update:model-value="onAnswerVariableUpdate"
                />
                <p class="field-help">{{ t('nodes.form.save_to_help') }}</p>
            </div>
        </AccordionSection>

        <AccordionSection :title="t('nodes.form.section_profile')" :badge="Object.keys(mapping).length > 0 ? Object.keys(mapping).length : null">
            <p class="field-help">{{ t('nodes.form.profile_help') }}</p>
            <p v-if="mappingIgnored" class="field-help form-config-warn" data-test="profile-unapplied">{{ t('nodes.form.profile_unapplied') }}</p>

            <p v-if="selectedForm === null" class="field-help" data-test="profile-pick-first">{{ t('nodes.form.profile_pick_first') }}</p>

            <template v-else>
                <div v-for="field in mappableFields" :key="field.id" class="config-field" data-test="profile-row">
                    <div class="field-label">
                        {{ labelOf(field) }}
                        <code class="form-config-id">{{ field.id }}</code>
                    </div>
                    <input
                        class="field-input"
                        data-test="profile-target"
                        :placeholder="t('nodes.form.profile_placeholder')"
                        :value="targetOf(field.id)"
                        @input="setTarget(field.id, ($event.target as HTMLInputElement).value)"
                    >
                    <p v-if="isInvalidTarget(field.id)" class="field-help form-config-warn" data-test="profile-invalid">
                        {{ t('nodes.form.profile_invalid') }}
                    </p>
                </div>

                <div v-for="key in staleKeys" :key="`stale-${key}`" class="config-field" data-test="profile-stale">
                    <div class="field-label"><code class="form-config-id">{{ key }}</code></div>
                    <p class="field-help form-config-warn">{{ t('nodes.form.profile_stale') }}</p>
                    <button type="button" class="form-config-action" data-test="profile-stale-remove" @click="removeKey(key)">
                        {{ t('nodes.form.profile_remove') }}
                    </button>
                </div>
            </template>
        </AccordionSection>
    </div>
</template>

<style scoped>
.form-config-warn { color: var(--amber); }
.form-config-id {
    margin-left: 6px;
    font-family: var(--font-mono);
    font-size: 11px;
    color: var(--text-3);
}
.form-config-action {
    margin-top: 4px;
    padding: 0;
    border: none;
    background: transparent;
    font-size: 11.5px;
    color: var(--primary);
    cursor: pointer;
}
.form-config-action:hover { text-decoration: underline; }
</style>
