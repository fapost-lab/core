<script setup lang="ts">
import {computed, ref, watch} from 'vue'
import AccordionSection from '../AccordionSection.vue'
import KeyboardListEditor from './KeyboardListEditor.vue'
import VariableStorageEditor from '@builder/components/editor/variables/VariableStorageEditor.vue'
import {useKnownGroups} from '@builder/composables/useKnownGroups'
import {useTranslations} from '@builder/composables/useTranslations'
import {useBuilderStore} from '@builder/store/builderStore'
import {compileVariable, decodeInputVariable} from '@builder/utils/variableCompiler'
import {storedTypeForInput} from '@builder/utils/inputVariableType'
import type {Variable} from '@builder/dto/types'

interface KbButton {
    id: string
    label?: unknown
    row?: number
    order?: number
    type?: string
    value?: string
    [key: string]: unknown
}

const builderStore = useBuilderStore()
const {t} = useTranslations()

const props = defineProps({
    node:   { type: Object, required: true },
    schema: { type: Object, required: true },
})

const emit = defineEmits(['update:config'])

// Backend enum: App\Domains\Flow\Enums\InputExpectedType. Order matches the
// taxonomy doc — textual first, then select-like, platform-native, media.
const INPUT_TYPES = [
    'text', 'number', 'email', 'phone', 'date', 'select', 'confirm', 'contact', 'location',
    'file', 'image', 'document', 'video', 'voice', 'audio',
] as const
const inputTypes = computed(() => INPUT_TYPES.map((value) => ({value, label: t(`nodes.input.types.${value}`)})))

// Phone formats come from the assistant's served countries (configured in
// assistant settings). The author may narrow to one or accept any of them.
const assistantCountries = computed(() => builderStore.availableCountries)
const phoneCountryOptions = computed(() => [
    { value: '', label: t('nodes.input.country_any') },
    ...assistantCountries.value,
])

const knownGroups = useKnownGroups()

const baseLanguage = computed(() => builderStore.contentBaseLanguage)

const config       = computed(() => (props.node.config ?? {}) as Record<string, unknown>)
const expectedType = computed(() => (config.value.expected_type as string | undefined) ?? 'text')
const isSelect     = computed(() => expectedType.value === 'select' || expectedType.value === 'confirm')
const buttons      = computed(() => (Array.isArray(config.value.buttons) ? config.value.buttons : []) as KbButton[])
const validation   = computed(() => (config.value.validation as Record<string, unknown> | undefined) ?? {})

function localizedFieldValue(raw: unknown): string {
    if (raw == null) return ''
    if (typeof raw === 'string') return raw
    if (typeof raw === 'object') {
        const map = raw as Record<string, unknown>
        return String(map[baseLanguage.value] ?? Object.values(map)[0] ?? '')
    }
    return String(raw)
}

function emitLocalizedField(key: string, value: string) {
    const existing = props.node.config?.[key]
    if (existing && typeof existing === 'object') {
        emit('update:config', {[key]: {...(existing as Record<string, unknown>), [baseLanguage.value]: value}})
        return
    }
    emit('update:config', {[key]: {[baseLanguage.value]: value}})
}

// Inside a loop body, freshly-added inputs default to "store as list" so each
// iteration accumulates instead of overwriting. Only seeds brand-new variables.
const inLoop = computed(() => builderStore.isNodeInLoopBody(String(props.node.id)))

// Read-only type caption for the variable card. Shows what is actually STORED
// (via storedTypeForInput) — a "photo" input stores a media reference, not a
// photo. Wrapped in "List of …" when accumulating.
const variableTypeDisplay = computed(() => {
    const label = t(`nodes.input.stored_types.${storedTypeForInput(expectedType.value).labelKey}`)
    return variable.value.isList ? t('nodes.input.stored_list').replace(':type', label) : label
})

function decodeVariableWithLoopDefault(): Variable {
    const cfg = (props.node.config ?? {}) as Record<string, unknown>
    const decoded = decodeInputVariable(cfg)
    if (!cfg.variable && inLoop.value && !decoded.isList) {
        decoded.isList = true
    }
    return decoded
}

const variable = ref<Variable>(decodeVariableWithLoopDefault())

watch(
    () => props.node.id,
    () => {
        variable.value = decodeVariableWithLoopDefault()
    },
)

function update(key: string, value: unknown) {
    emit('update:config', { [key]: value })
}

function updateValidation(patch: Record<string, unknown>) {
    const next = { ...validation.value, ...patch }
    // Strip empty/null keys so the persisted config stays tight.
    for (const k of Object.keys(next)) {
        const v = next[k]
        if (v === '' || v === null || v === undefined) delete next[k]
    }
    emit('update:config', { validation: next })
}

function onVariableUpdate(next: Variable) {
    variable.value = next
    emit('update:config', {
        variable: compileVariable(next),
        save_to:  undefined,
    })
}

function updateConfirmLabel(idx: number, label: string) {
    const next = buttons.value.map((btn, i) =>
        i === idx ? { ...btn, label: { ...((typeof btn.label === 'object' && btn.label !== null ? btn.label : {}) as Record<string, unknown>), [baseLanguage.value]: label } } : btn
    )
    update('buttons', next)
}

function seedConfirmButtons() {
    const yesId = crypto.randomUUID()
    const noId  = crypto.randomUUID()
    emit('update:config', {
        buttons: [
            { id: yesId, type: 'callback', label: { [baseLanguage.value]: 'Yes' }, value: 'yes', row: 0, order: 0 },
            { id: noId,  type: 'callback', label: { [baseLanguage.value]: 'No'  }, value: 'no',  row: 0, order: 1 },
        ],
    })
}

function onTypeChange(newType: string) {
    // Seed buttons on first switch into confirm so the user has a working keyboard
    // immediately. The seed call emits its own config patch — we then emit
    // expected_type separately so both land in the store.
    if (newType === 'confirm' && buttons.value.length === 0) {
        seedConfirmButtons()
    }

    // Keep variable.type in sync so the variable schema registry stores the
    // right type — the STORED type, not the raw expected_type (a photo input
    // stores a media-reference object, not a "photo").
    const updatedVariable = { ...variable.value, type: storedTypeForInput(newType).type }
    variable.value = updatedVariable

    const patch: Record<string, unknown> = {
        expected_type: newType,
        variable:      compileVariable(updatedVariable),
        // A legacy `save_to` next to `variable` is a conflict that publish refuses.
        save_to:       undefined,
    }
    if (Object.keys(validation.value).length > 0) {
        patch.validation = {}
    }
    emit('update:config', patch)
}
</script>

<template>
    <div class="accordion">
        <AccordionSection default-open :title="t('nodes.input.section_prompt')">
            <div class="config-field">
                <div class="field-label">{{ t('nodes.input.question') }}</div>
                <textarea
                    :value="localizedFieldValue(props.node.config?.prompt)"
                    class="field-input"
                    :placeholder="t('nodes.input.question_placeholder')"
                    rows="3"
                    @input="emitLocalizedField('prompt', ($event.target as HTMLTextAreaElement).value)"
                />
                <p class="field-help">{{ t('nodes.input.question_help') }}</p>
            </div>
        </AccordionSection>

        <AccordionSection :title="t('nodes.input.section_expected')" default-open>
            <div class="config-field">
                <div class="field-label">{{ t('nodes.input.type') }}</div>
                <select
                    class="field-input"
                    :value="expectedType"
                    @change="onTypeChange(($event.target as HTMLSelectElement).value)"
                >
                    <option v-for="opt in inputTypes" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
                </select>
                <p class="field-help">{{ t('nodes.input.type_help') }}</p>
            </div>

            <!-- Yes / No: only label editing, values are fixed -->
            <template v-if="expectedType === 'confirm'">
                <div class="config-field">
                    <div class="field-label">{{ t('nodes.input.confirm_labels') }}</div>
                    <div style="display:flex;flex-direction:column;gap:6px">
                        <div v-for="(btn, idx) in buttons" :key="btn.id" style="display:flex;align-items:center;gap:8px">
                            <span style="font-size:11px;color:var(--text-3);width:28px;text-align:right;flex-shrink:0">
                                {{ btn.value }}
                            </span>
                            <input
                                class="field-input"
                                style="flex:1"
                                :value="localizedFieldValue(btn.label)"
                                @input="updateConfirmLabel(idx, ($event.target as HTMLInputElement).value)"
                            >
                        </div>
                    </div>
                    <p class="field-help">{{ t('nodes.input.confirm_labels_help') }}</p>
                </div>
            </template>

            <!-- Select: full keyboard editor -->
            <template v-if="expectedType === 'select'">
                <div class="config-field">
                    <div class="field-label">{{ t('nodes.input.buttons') }}</div>
                    <KeyboardListEditor
                        :buttons="buttons"
                        :is-reply-keyboard="false"
                        save-to-type="string"
                        @update="update('buttons', $event)"
                    />
                    <p class="field-help">{{ t('nodes.input.buttons_help') }}</p>
                </div>
            </template>

            <template v-if="expectedType === 'text'">
                <div class="config-field" style="display:flex;gap:8px">
                    <div style="flex:1">
                        <div class="field-label">{{ t('nodes.input.min_length') }}</div>
                        <input
                            class="field-input"
                            type="number"
                            min="0"
                            :value="validation.min_length ?? ''"
                            @input="updateValidation({ min_length: ($event.target as HTMLInputElement).value === '' ? null : Number(($event.target as HTMLInputElement).value) })"
                        >
                    </div>
                    <div style="flex:1">
                        <div class="field-label">{{ t('nodes.input.max_length') }}</div>
                        <input
                            class="field-input"
                            type="number"
                            min="0"
                            :value="validation.max_length ?? ''"
                            @input="updateValidation({ max_length: ($event.target as HTMLInputElement).value === '' ? null : Number(($event.target as HTMLInputElement).value) })"
                        >
                    </div>
                </div>
                <div class="config-field">
                    <div class="field-label">{{ t('nodes.input.pattern') }}</div>
                    <input
                        class="field-input"
                        style="font-family:var(--font-mono);font-size:12px"
                        placeholder="/^[A-Z]{3}-\d+$/"
                        :value="validation.pattern ?? ''"
                        @input="updateValidation({ pattern: ($event.target as HTMLInputElement).value })"
                    >
                </div>
            </template>

            <template v-if="expectedType === 'number'">
                <div class="config-field" style="display:flex;gap:8px">
                    <div style="flex:1">
                        <div class="field-label">{{ t('nodes.input.min') }}</div>
                        <input
                            class="field-input"
                            type="number"
                            :value="validation.min ?? ''"
                            @input="updateValidation({ min: ($event.target as HTMLInputElement).value === '' ? null : Number(($event.target as HTMLInputElement).value) })"
                        >
                    </div>
                    <div style="flex:1">
                        <div class="field-label">{{ t('nodes.input.max') }}</div>
                        <input
                            class="field-input"
                            type="number"
                            :value="validation.max ?? ''"
                            @input="updateValidation({ max: ($event.target as HTMLInputElement).value === '' ? null : Number(($event.target as HTMLInputElement).value) })"
                        >
                    </div>
                </div>
                <div class="config-field">
                    <label style="display:flex;gap:6px;align-items:center;font-size:13px">
                        <input
                            type="checkbox"
                            :checked="!!validation.integer_only"
                            @change="updateValidation({ integer_only: ($event.target as HTMLInputElement).checked || null })"
                        >
                        {{ t('nodes.input.integer_only') }}
                    </label>
                </div>
            </template>

            <template v-if="expectedType === 'phone'">
                <div class="config-field">
                    <div class="field-label">{{ t('nodes.input.country') }}</div>
                    <template v-if="assistantCountries.length > 0">
                        <select
                            class="field-input"
                            :value="validation.country ?? ''"
                            @change="updateValidation({ country: ($event.target as HTMLSelectElement).value || null })"
                        >
                            <option v-for="c in phoneCountryOptions" :key="c.value" :value="c.value">{{ c.label }}</option>
                        </select>
                        <p class="field-help">{{ t('nodes.input.country_help') }}</p>
                    </template>
                    <p v-else class="field-help" style="color: var(--amber)">{{ t('nodes.input.country_none') }}</p>
                </div>
            </template>

            <template v-if="expectedType === 'date'">
                <div class="config-field">
                    <div class="field-label">{{ t('nodes.input.date_format') }}</div>
                    <select
                        class="field-input"
                        :value="validation.format ?? 'Y-m-d'"
                        @change="updateValidation({ format: ($event.target as HTMLSelectElement).value })"
                    >
                        <optgroup :label="t('nodes.input.date_ymd')">
                            <option value="Y-m-d">2026-05-31</option>
                            <option value="Y.m.d">2026.05.31</option>
                            <option value="Y/m/d">2026/05/31</option>
                        </optgroup>
                        <optgroup :label="t('nodes.input.date_dmy')">
                            <option value="d-m-Y">31-05-2026</option>
                            <option value="d.m.Y">31.05.2026</option>
                            <option value="d/m/Y">31/05/2026</option>
                        </optgroup>
                        <optgroup :label="t('nodes.input.date_mdy')">
                            <option value="m-d-Y">05-31-2026</option>
                            <option value="m.d.Y">05.31.2026</option>
                            <option value="m/d/Y">05/31/2026</option>
                        </optgroup>
                        <optgroup :label="t('nodes.input.date_short')">
                            <option value="d-m-y">31-05-26</option>
                            <option value="d.m.y">31.05.26</option>
                            <option value="d/m/y">31/05/26</option>
                        </optgroup>
                    </select>
                    <p class="field-help">{{ t('nodes.input.date_help') }}</p>
                </div>
            </template>

            <template v-if="expectedType === 'contact' || expectedType === 'location'">
                <div class="config-field">
                    <div class="field-label">{{ t('nodes.input.button_label') }}</div>
                    <input
                        class="field-input"
                        :value="localizedFieldValue(props.node.config?.request_button_label)"
                        :placeholder="expectedType === 'contact' ? t('nodes.input.share_contact') : t('nodes.input.share_location')"
                        @input="emitLocalizedField('request_button_label', ($event.target as HTMLInputElement).value)"
                    >
                    <p class="field-help">
                        {{ expectedType === 'contact' ? t('nodes.input.share_contact_help') : t('nodes.input.share_location_help') }}
                    </p>
                </div>
            </template>
        </AccordionSection>

        <AccordionSection :title="t('nodes.input.section_variable')" default-open>
            <VariableStorageEditor
                :model-value="variable"
                :type-options="inputTypes"
                :known-groups="knownGroups"
                :owner-node-id="String(props.node.id)"
                :show-type="false"
                :type-display="variableTypeDisplay"
                show-storage
                show-group
                show-list
                @update:model-value="onVariableUpdate"
            />
        </AccordionSection>

        <AccordionSection :title="t('nodes.input.section_retry')">
            <div class="config-field">
                <div class="field-label">{{ t('nodes.input.retry_limit') }}</div>
                <input
                    class="field-input"
                    type="number"
                    min="0"
                    style="width:100px"
                    :value="props.node.config?.retry_limit ?? 3"
                    @input="update('retry_limit', ($event.target as HTMLInputElement).value === '' ? null : Number(($event.target as HTMLInputElement).value))"
                >
                <p class="field-help">{{ t('nodes.input.retry_limit_help') }}</p>
            </div>
            <div class="config-field">
                <div class="field-label">{{ t('nodes.input.on_invalid') }}</div>
                <input
                    class="field-input"
                    :value="localizedFieldValue(props.node.config?.on_invalid_message)"
                    :placeholder="t('nodes.input.on_invalid_placeholder')"
                    @input="emitLocalizedField('on_invalid_message', ($event.target as HTMLInputElement).value)"
                >
                <p class="field-help">{{ t('nodes.input.on_invalid_help') }}</p>
            </div>
        </AccordionSection>

        <AccordionSection :title="t('nodes.input.meta')">
            <div class="config-field">
                <div class="field-label">{{ t('nodes.input.node_id') }}</div>
                <input
                    class="field-input"
                    style="font-family:var(--font-mono);font-size:11.5px"
                    :value="props.node.id"
                    readonly
                >
            </div>
        </AccordionSection>
    </div>
</template>
