<script setup lang="ts">
import {computed} from 'vue'
import {useSelectionStore} from '@builder/store/selectionStore'
import {useBuilderStore} from '@builder/store/builderStore'
import {useRegistryStore} from '@builder/store/registryStore'
import type {NodeConfig} from '@builder/dto/types'
import {useConfigResize} from '@builder/composables/useConfigResize'
import {NON_PARAMETERIZABLE_NODE_TYPES} from '@builder/utils/templateNodes'
import {nodeColors} from '@builder/utils/nodeColors'
import {fallbackTypeLabel, isNodeUnavailable, nodeAvailability, unavailableReason} from '@builder/utils/nodeAvailability'
import {useTranslations} from '@builder/composables/useTranslations'
import NodeIcon from '@builder/components/NodeIcon.vue'
import SchemaConfigRenderer from './config/SchemaConfigRenderer.vue'
import SendMessageConfig from './config/overrides/SendMessageConfig.vue'
import InputConfig from './config/overrides/InputConfig.vue'
import ConditionConfig from './config/overrides/ConditionConfig.vue'
import AssignConfig from './config/overrides/AssignConfig.vue'
import AuthRequestConfig from './config/overrides/AuthRequestConfig.vue'
import CallConfig from './config/overrides/CallConfig.vue'
import NotifyConfig from './config/overrides/NotifyConfig.vue'
import AskPersonConfig from './config/overrides/AskPersonConfig.vue'
import SetTagConfig from './config/overrides/SetTagConfig.vue'
import LoopConfig from './config/overrides/LoopConfig.vue'
import LoopEndConfig from './config/overrides/LoopEndConfig.vue'
import FormConfig from './config/overrides/FormConfig.vue'
import TemplateConfig from './config/overrides/TemplateConfig.vue'
import TemplateParameterDeclarations from './config/TemplateParameterDeclarations.vue'
import TriggerConfig from './config/overrides/TriggerConfig.vue'

// Core bespoke config panels. A type without an override falls back to the
// generic schema renderer.
const OVERRIDES: Record<string, object> = {
    send_message: SendMessageConfig,
    input: InputConfig,
    condition: ConditionConfig,
    branch: ConditionConfig,
    assign:   AssignConfig,
    call: CallConfig,
    set_tag: SetTagConfig,
    notify: NotifyConfig,
    ask_person: AskPersonConfig,
    auth_request: AuthRequestConfig,
    loop: LoopConfig,
    loop_end: LoopEndConfig,
    template: TemplateConfig,
    form: FormConfig,
}

const selectionStore = useSelectionStore()
const builderStore   = useBuilderStore()
const registryStore  = useRegistryStore()
const { t } = useTranslations()
const { width, handleRef } = useConfigResize()

const selectedNode = computed(() =>
    builderStore.definition.nodes.find((n) => n.id === selectionStore.selectedNodeId) ?? null
)

const selectedTrigger = computed(() =>
    builderStore.triggers.find((item) => item.id === selectionStore.selectedTriggerId) ?? null
)

const isTriggerSelected = computed(() => null !== selectedTrigger.value)

// The panel is a right-side drawer: it slides in only while a node (or the
// trigger) is selected, leaving the canvas full-width the rest of the time.
const isOpen = computed(() => null !== selectedNode.value || isTriggerSelected.value)

function close() {
    selectionStore.clear()
}

const handlerMeta = computed(() =>
    selectedNode.value
        ? registryStore.getByType(selectedNode.value.type, selectedNode.value.version)
        : null
)

const configComponent = computed(() => {
    if (!selectedNode.value) return null
    const type = selectedNode.value.type
    return OVERRIDES[type] ?? SchemaConfigRenderer
})

const colors = computed(() =>
    selectedNode.value ? nodeColors(selectedNode.value.type) : null
)

const nodeTypeLabel = computed(() => {
    if (!selectedNode.value) return ''
    if (handlerMeta.value?.label) return handlerMeta.value.label
    return fallbackTypeLabel(selectedNode.value.type)
})

// A node of a turned-off or missing Solution: the form is read-only and the stored config is never rewritten.
const availability = computed(() =>
    selectedNode.value ? nodeAvailability(selectedNode.value.type, handlerMeta.value) : { state: 'available' as const },
)
const readOnly = computed(() => builderStore.readOnly || isNodeUnavailable(availability.value))
// A stopped workspace is the other reason for a read-only form; the banner above the builder explains it.
const unavailableText = computed(() => (isNodeUnavailable(availability.value) ? unavailableReason(availability.value, t) : ''))
const readOnlyText = computed(() => (isNodeUnavailable(availability.value) ? t('nodes.unavailable.read_only') : t('read_only.node')))
const hasSchemaFields = computed(() => Object.keys(handlerMeta.value?.config_schema ?? {}).length > 0)
// An available node in a view-only builder still shows its form (inert); an unavailable one only when its schema is known.
const showReadOnlyForm = computed(() => hasSchemaFields.value || (builderStore.readOnly && !isNodeUnavailable(availability.value)))

function updateConfig(patch: unknown) {
    if (!selectionStore.selectedNodeId) return
    builderStore.updateNodeConfig(selectionStore.selectedNodeId, patch as NodeConfig)
}

function updateTrigger(patch: unknown) {
    if (!selectedTrigger.value) return
    builderStore.updateTrigger(selectedTrigger.value.id, patch as Record<string, unknown>)
}

function deleteTrigger() {
    if (!selectedTrigger.value) return
    const id = selectedTrigger.value.id
    selectionStore.clear()
    builderStore.deleteTrigger(id)
}
</script>

<template>
    <div
        class="panel-config panel-config--drawer"
        :class="{
            'panel-config--val-open': builderStore.validationOpen,
            'panel-config--open': isOpen,
        }"
        :style="{ width: `${width}px` }"
    >
        <!-- resize handle -->
        <div ref="handleRef" class="config-resize-handle" />

        <!-- close drawer -->
        <button class="config-width-toggle" title="Close" @click="close">▶</button>

        <template v-if="isOpen">
            <template v-if="isTriggerSelected">
                <div class="config-card-wrap">
                    <div class="config-card">
                        <div class="config-card-header">
                            <div
                                class="node-type-icon"
                                style="width:28px;height:28px;background:var(--sky-bg);color:var(--sky)"
                            >
                                <!-- Trigger isn't a node — render its own custom svg
                                     inline. Same monochrome line style as NodeIcon. -->
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                     stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"
                                     style="width:100%;height:100%;padding:14%;box-sizing:border-box">
                                    <path d="M13 3L5 13h6l-1 8 8-10h-6z" />
                                </svg>
                            </div>
                            <div style="flex:1;min-width:0">
                                <div class="config-node-title">Trigger</div>
                                <span class="config-node-type">Flow entry configuration</span>
                            </div>
                            <button class="config-close-btn" title="Close" @click="close">×</button>
                        </div>
                        <div class="config-card-body">
                            <div :class="{ 'config-readonly': builderStore.readOnly }" :inert="builderStore.readOnly">
                                <TriggerConfig
                                    :trigger="selectedTrigger"
                                    :available-events="builderStore.availableEvents"
                                    :flow-id="builderStore.flowId"
                                    :webhook-endpoints="builderStore.webhookEndpoints"
                                    :trigger-states="builderStore.triggerStates"
                                    :api-trigger="builderStore.apiTrigger"
                                    :read-only="builderStore.readOnly"
                                    :flush-draft="builderStore.flushDraft"
                                    @webhook-endpoint="builderStore.setWebhookEndpoint"
                                    @trigger-states="builderStore.setTriggerStates"
                                    @update:trigger="updateTrigger"
                                    @delete:trigger="deleteTrigger"
                                />
                            </div>
                        </div>
                    </div>
                </div>
            </template>

            <!-- node config -->
            <template v-else-if="selectedNode">
                <div class="config-card-wrap">
                    <div class="config-card">
                        <div class="config-card-header">
                            <div
                                v-if="colors"
                                class="node-type-icon"
                                style="width:28px;height:28px"
                                :style="{ background: colors.bg, color: colors.color }"
                            ><NodeIcon :type="selectedNode.type" /></div>
                            <div style="flex:1;min-width:0">
                                <div class="config-node-title">
                                    {{ nodeTypeLabel }}
                                    <span class="config-node-meta">· V{{ selectedNode.version }}</span>
                                    <span v-if="selectedNode.id" class="config-node-meta">· {{
                                            selectedNode.id.slice(-6)
                                        }}</span>
                                </div>
                            </div>
                            <button class="config-close-btn" title="Close" @click="close">×</button>
                        </div>
                        <div class="config-card-body">
                            <template v-if="readOnly">
                                <p class="config-unavailable-notice">
                                    <template v-if="unavailableText">{{ unavailableText }}<br></template>{{ readOnlyText }}
                                </p>
                                <div v-if="showReadOnlyForm" class="config-readonly" inert>
                                    <component
                                        :is="configComponent"
                                        :node="selectedNode"
                                        :schema="handlerMeta?.config_schema ?? {}"
                                    />
                                </div>
                            </template>
                            <component
                                :is="configComponent"
                                v-else
                                :node="selectedNode"
                                :schema="handlerMeta?.config_schema ?? {}"
                                @update:config="updateConfig"
                            />
                            <TemplateParameterDeclarations
                                v-if="!readOnly && builderStore.isTemplate && !NON_PARAMETERIZABLE_NODE_TYPES.includes(selectedNode.type)"
                                :node-id="selectedNode.id"
                                :node-type="selectedNode.type"
                                :schema="handlerMeta?.config_schema ?? {}"
                            />
                        </div>
                    </div>
                </div>
            </template>
        </template>
    </div>
</template>

<style scoped>
.config-width-toggle {
    position: absolute;
    left: -14px;
    top: 50%;
    transform: translateY(-50%);
    width: 14px; height: 40px;
    background: var(--surface);
    border: 1px solid var(--border);
    border-right: none;
    border-radius: 5px 0 0 5px;
    cursor: pointer;
    display: flex; align-items: center; justify-content: center;
    font-size: 9px; color: var(--text-3);
    z-index: 21;
    opacity: 0;
    transition: opacity .15s, color .15s;
}
.panel-config--open:hover .config-width-toggle { opacity: 1; }
.config-width-toggle:hover { color: var(--primary); }

/* × in the card header — primary affordance to dismiss the drawer. */
.config-close-btn {
    flex-shrink: 0;
    width: 22px; height: 22px;
    display: flex; align-items: center; justify-content: center;
    border: none;
    background: transparent;
    border-radius: 5px;
    cursor: pointer;
    font-size: 17px; line-height: 1;
    color: color-mix(in srgb, var(--band-fg) 80%, transparent);
    transition: background .12s, color .12s;
}
.config-close-btn:hover { background: color-mix(in srgb, var(--band-fg) 18%, transparent); color: var(--band-fg); }
</style>
