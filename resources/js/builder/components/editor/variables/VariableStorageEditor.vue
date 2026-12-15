<script lang="ts">
interface TypeOption {
    value: string
    label: string
}

// Default types — broad set; nodes that need a narrower one pass `typeOptions` explicitly.
const DEFAULT_TYPES = [
    'text', 'number', 'phone', 'email', 'contact', 'select', 'confirm', 'file', 'photo', 'location', 'date', 'json',
] as const

// Reserved attribute names that collide with canonical contact columns or
// JSON envelope keys — see Contact Domain in CLAUDE.md.
const RESERVED_NAMES: ReadonlySet<string> = new Set([
    'id', 'channel_id', 'tenant_id', 'external_id',
    'meta', 'language', 'is_blocked',
    'created_at', 'updated_at',
])

const RESERVED_GROUPS: ReadonlySet<string> = new Set(['meta'])

const NAME_PATTERN = /^[A-Za-z0-9_]+$/

export type { TypeOption }
</script>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import StorageRadio from './StorageRadio.vue'
import GroupSelect from './GroupSelect.vue'
import NameSelect from './NameSelect.vue'
import { useTranslations } from '@builder/composables/useTranslations'
import { useFlowVariables } from '@builder/composables/useFlowVariables'
import { LIST_DEFAULT_SIZE, LIST_MAX_SIZE, LIST_MIN_SIZE } from '@builder/dto/types'
import type { Variable, VariableStorage, VariableType } from '@builder/dto/types'
import { isValidListSize } from '@builder/utils/variableCompiler'

const props = withDefaults(defineProps<{
    modelValue:   Variable | null
    typeOptions?: TypeOption[]
    knownGroups?: string[]
    showGroup?:   boolean
    showStorage?: boolean
    showType?:    boolean
    /** Show the "Store as list" toggle — turns the variable into an append-only array. */
    showList?:    boolean
    /**
     * Read-only type caption shown when the Type dropdown is hidden
     * (showType=false) — e.g. Input derives the type from "Expected input".
     */
    typeDisplay?: string | null
    /**
     * ID of the node this editor belongs to. Used to exclude the node's own
     * registrations from cross-namespace conflict detection — otherwise the
     * editor would flag the variable it's currently writing as a duplicate.
     */
    ownerNodeId?: string
}>(), {
    typeOptions: undefined,
    knownGroups: () => [],
    showGroup:   true,
    showStorage: true,
    showType:    true,
    showList:    false,
    typeDisplay: null,
    ownerNodeId: '',
})

const emit = defineEmits<{
    (e: 'update:modelValue', value: Variable): void
}>()

const { t } = useTranslations()

const typeOptions = computed<TypeOption[]>(() =>
    props.typeOptions ?? DEFAULT_TYPES.map((value) => ({ value, label: t(`variable_editor.types.${value}`) })),
)

function defaultVariable(): Variable {
    return {
        name:    '',
        type:    (typeOptions.value[0]?.value ?? 'text') as VariableType,
        storage: 'contact',
        group:   null,
        isList:  false,
    }
}

// Coerce any external (possibly partial / null-bearing) variable shape into a
// well-formed Variable so downstream computeds can rely on `name` being a
// string and `group` being string|null. The prop is typed `Variable | null`,
// but callers may hand us loaded config with missing/null fields.
function normalize(input: Variable | null): Variable {
    const base = input ?? defaultVariable()
    return {
        name:    typeof base.name === 'string' ? base.name : '',
        type:    (base.type ?? typeOptions.value[0]?.value ?? 'text') as VariableType,
        storage: base.storage === 'session' ? 'session' : 'contact',
        group:   typeof base.group === 'string' && base.group !== '' ? base.group : null,
        isList:  base.isList === true,
        // Kept even when out of range so the error stays visible; the compiler drops an invalid value.
        maxSize: typeof base.maxSize === 'number' && Number.isFinite(base.maxSize) ? base.maxSize : null,
    }
}

const state = ref<Variable>(normalize(props.modelValue))

// Local mirror — keep external updates in sync with the editor's local
// state without dropping in-flight edits.
watch(() => props.modelValue, (next) => {
    if (next && next !== state.value) {
        state.value = normalize(next)
    }
}, { deep: true })

const localKnownGroups = ref<string[]>([...props.knownGroups])
watch(() => props.knownGroups, (next) => {
    localKnownGroups.value = [...next]
})

const { userVars } = useFlowVariables()

// All known variable names — flat across storages, excluding the owning node.
// Cross-namespace uniqueness means a name lives in at most one storage; the
// suggestion list is global.
const knownNames = computed<string[]>(() =>
    [...existingByName.value.keys()].sort(),
)

// Name → existing registration: { storage, group }. Used to lock the storage
// radio when the user picks an already-registered name. Skips entries owned
// by the editor's own node so the in-progress edit doesn't conflict with
// itself.
interface ExistingHit { storage: VariableStorage; group: string | null }
const existingByName = computed<Map<string, ExistingHit>>(() => {
    const out = new Map<string, ExistingHit>()
    for (const v of userVars.value) {
        if (props.ownerNodeId !== '' && v.sourceNodeId === props.ownerNodeId) continue
        const last = v.pathSegments.at(-1) ?? ''
        if (last === '' || out.has(last)) continue
        const storage: VariableStorage = v.source.kind === 'contact-profile' ? 'contact' : 'session'
        out.set(last, { storage, group: v.group })
    }
    return out
})

const existingForCurrent = computed<ExistingHit | null>(() => {
    const name = state.value.name.trim()
    if (name === '') return null
    return existingByName.value.get(name) ?? null
})

const storageLocked = computed<boolean>(() => existingForCurrent.value !== null)

// Tracks the last name explicitly chosen from the NameSelect dropdown.
// When the user picks from the list they know it exists — suppress the warning.
const pickedName = ref<string | null>(null)

const isExistingName = computed<boolean>(() => {
    const name = state.value.name.trim()
    if (name === '' || pickedName.value === name) return false
    return knownNames.value.includes(name)
})

const nameError = computed<string | null>(() => {
    const name = state.value.name
    if (name === '') {
        return t('variable_editor.name_required')
    }
    if (name.includes('.')) {
        return t('variable_editor.name_depth')
    }
    if (!NAME_PATTERN.test(name)) {
        return t('variable_editor.name_chars')
    }
    if (RESERVED_NAMES.has(name)) {
        return t('variable_editor.name_reserved')
    }
    return null
})

const groupError = computed<string | null>(() => {
    const group = state.value.group
    if (group !== null && RESERVED_GROUPS.has(group)) {
        return t('variable_editor.group_reserved')
    }
    return null
})

const groupVisible = computed<boolean>(
    () => props.showGroup && state.value.storage === 'contact',
)

function emitUpdate() {
    const snapshot: Variable = {
        name:    state.value.name,
        type:    state.value.type,
        storage: state.value.storage,
        group:   state.value.storage === 'contact' ? state.value.group : null,
        isList:  state.value.isList === true,
        maxSize: state.value.maxSize ?? null,
    }
    emit('update:modelValue', snapshot)
}

function onNamePick(value: string) {
    pickedName.value = value
}

function onNameSelect(value: string) {
    // Reset pick tracking when the user manually types a different name
    if (pickedName.value !== null && pickedName.value !== value) {
        pickedName.value = null
    }
    state.value.name = value

    // Cross-namespace uniqueness: a name is owned by exactly one storage.
    // If the user picks/types a name that's already registered elsewhere,
    // snap the editor onto that storage + group so the binding stays valid.
    const hit = existingByName.value.get(value.trim())
    if (hit) {
        state.value.storage = hit.storage
        state.value.group   = hit.storage === 'contact' ? hit.group : null
    }

    emitUpdate()
}

function onTypeChange(event: Event) {
    state.value.type = (event.target as HTMLSelectElement).value as VariableType
    emitUpdate()
}

function onListChange(event: Event) {
    state.value.isList = (event.target as HTMLInputElement).checked
    emitUpdate()
}

// Shown for a contact list only: the registry applies max_size to contact lists, a session list is not capped.
const maxSizeVisible = computed<boolean>(
    () => state.value.isList === true && state.value.storage === 'contact',
)

const maxSizeError = computed<string | null>(() => {
    const value = state.value.maxSize
    if (value === null || value === undefined || isValidListSize(value)) {
        return null
    }
    return t('variable_editor.max_size_error')
        .replace(':min', String(LIST_MIN_SIZE))
        .replace(':max', String(LIST_MAX_SIZE))
})

function onMaxSizeInput(event: Event) {
    const raw = (event.target as HTMLInputElement).value.trim()
    // Empty means "platform default"; an invalid number is kept so the error shows and the compiler drops it.
    state.value.maxSize = raw === '' ? null : Number(raw)
    emitUpdate()
}

function onStorageChange(value: VariableStorage) {
    state.value.storage = value
    if (value === 'session') {
        state.value.group = null
    }
    emitUpdate()
}

function onGroupChange(value: string | null) {
    state.value.group = value
    emitUpdate()
}

function onGroupCreate(name: string) {
    if (!localKnownGroups.value.includes(name)) {
        localKnownGroups.value = [...localKnownGroups.value, name].sort()
    }
}
</script>

<template>
    <div class="variable-storage-editor">
        <div class="vse-section-title">{{ t('variable_editor.title') }}</div>

        <div class="vse-card">
            <div class="vse-row">
                <label class="vse-label">{{ t('variable_editor.name') }}:</label>
                <div class="vse-control">
                    <NameSelect
                        :model-value="state.name"
                        :known-names="knownNames"
                        :class="{ 'vse-name-error': nameError }"
                        placeholder="my_variable"
                        @pick="onNamePick"
                        @update:model-value="onNameSelect"
                    />
                    <div v-if="nameError" class="vse-error">{{ nameError }}</div>
                    <div v-else-if="isExistingName" class="vse-hint vse-hint--warn">
                        {{ t('variable_editor.name_exists') }}
                    </div>
                    <div v-else class="vse-hint">{{ t('variable_editor.name_hint') }}</div>
                </div>
            </div>

            <div v-if="props.showType" class="vse-row">
                <label class="vse-label">{{ t('variable_editor.type') }}:</label>
                <div class="vse-control">
                    <select
                        class="vse-input"
                        :value="state.type"
                        @change="onTypeChange"
                    >
                        <option
                            v-for="opt in typeOptions"
                            :key="opt.value"
                            :value="opt.value"
                        >
                            {{ opt.label }}
                        </option>
                    </select>
                </div>
            </div>

            <div v-if="!props.showType && props.typeDisplay" class="vse-row vse-row-inline">
                <label class="vse-label">{{ t('variable_editor.type') }}:</label>
                <div class="vse-control vse-control-inline">
                    <span class="vse-type-display">{{ props.typeDisplay }}</span>
                </div>
            </div>

            <div v-if="props.showList" class="vse-row vse-row-inline">
                <label class="vse-label">{{ t('variable_editor.list') }}:</label>
                <div class="vse-control vse-control-inline">
                    <label class="vse-toggle">
                        <input
                            type="checkbox"
                            :checked="state.isList === true"
                            @change="onListChange"
                        >
                        <span>{{ t('variable_editor.list_toggle') }}</span>
                    </label>
                </div>
            </div>

            <div v-if="maxSizeVisible" class="vse-row">
                <label class="vse-label">{{ t('variable_editor.keep_last') }}:</label>
                <div class="vse-control">
                    <input
                        class="vse-input"
                        :class="{ 'vse-input--error': maxSizeError }"
                        type="number"
                        inputmode="numeric"
                        step="1"
                        :min="LIST_MIN_SIZE"
                        :max="LIST_MAX_SIZE"
                        :value="state.maxSize ?? ''"
                        :placeholder="String(LIST_DEFAULT_SIZE)"
                        @input="onMaxSizeInput"
                    >
                    <div v-if="maxSizeError" class="vse-error">{{ maxSizeError }}</div>
                    <div v-else class="vse-hint">{{ t('variable_editor.max_size_hint').replace(':default', String(LIST_DEFAULT_SIZE)) }}</div>
                </div>
            </div>

            <div v-if="props.showStorage" class="vse-row vse-row-inline">
                <label class="vse-label">{{ t('variable_editor.save_to') }}:</label>
                <div class="vse-control vse-control-inline">
                    <StorageRadio
                        :model-value="state.storage"
                        :disabled="storageLocked"
                        @update:model-value="onStorageChange"
                    />
                    <span v-if="storageLocked" class="vse-hint vse-hint--warn vse-hint--inline">
                        {{ t('variable_editor.locked').replace(':storage', t(`variable_editor.storage_${existingForCurrent?.storage}`)) }}
                    </span>
                </div>
            </div>

            <div v-if="groupVisible" class="vse-row">
                <label class="vse-label">{{ t('variable_editor.group') }}:</label>
                <div class="vse-control">
                    <GroupSelect
                        :model-value="state.group"
                        :known-groups="localKnownGroups"
                        @update:model-value="onGroupChange"
                        @create="onGroupCreate"
                    />
                    <div v-if="groupError" class="vse-error">{{ groupError }}</div>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.variable-storage-editor {
    display: flex;
    flex-direction: column;
    gap: 6px;
}
.vse-section-title {
    font-size: 12px;
    font-weight: 600;
    color: var(--text-2);
    text-transform: uppercase;
    letter-spacing: 0.04em;
}
.vse-card {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 12px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--surface-2);
}
.vse-row {
    display: flex;
    align-items: flex-start;
    gap: 8px;
}
.vse-row-inline {
    align-items: center;
}
.vse-control-inline {
    flex-direction: row;
    align-items: center;
}
.vse-label {
    flex: 0 0 70px;
    padding-top: 7px;
    font-size: 12px;
    color: var(--text-2);
}
.vse-control {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4px;
}
.vse-input {
    width: 100%;
    padding: 6px 10px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--surface);
    color: var(--text);
    font-size: 13px;
    font-family: inherit;
}
.vse-input:focus {
    outline: none;
    border-color: var(--primary);
}
.vse-input--error {
    border-color: var(--rose);
}
.vse-name-error :deep(.ns-trigger),
.vse-name-error :deep(.ns-input) {
    border-color: var(--rose);
}
.vse-error {
    font-size: 11px;
    color: var(--rose);
    line-height: 1.3;
}
.vse-hint {
    font-size: 11px;
    color: var(--text-3);
    line-height: 1.3;
}
.vse-hint--warn {
    color: var(--amber);
}
.vse-hint--inline {
    padding-left: 8px;
}
.vse-toggle {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    color: var(--text-2);
    cursor: pointer;
}
.vse-toggle input {
    cursor: pointer;
}
.vse-type-display {
    font-size: 12.5px;
    color: var(--text);
    padding: 4px 10px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--surface);
}
</style>
