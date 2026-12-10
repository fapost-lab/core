<script lang="ts">
import { AppShell } from '@console/shell'

export default { layout: AppShell }
</script>

<script setup lang="ts">
import { computed } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import FlowForm from './Form.vue'
import type { ContentGroupOption } from '../ContentGroups/types'
import type { FlowsPageProps } from './types'

defineProps<{
  groups: ContentGroupOption[]
  expressionEngines: string[]
  defaultEngine: string
  can: { createGroup: boolean }
  urls: { index: string; submit: string; storeGroup: string }
}>()

const t = computed(() => usePage<FlowsPageProps>().props.translations.console.flows)
</script>

<template>
  <Head :title="t.create_title" />

  <div class="flex w-full flex-col gap-5">
    <h1 class="font-display text-[28px] leading-tight font-semibold">{{ t.create_title }}</h1>

    <FlowForm
      :initial="{ name: '', groupId: null, description: null, isPublic: true, loggingEnabled: false, expressionEngine: defaultEngine }"
      method="post"
      :submit-url="urls.submit"
      :cancel-url="urls.index"
      :groups="groups"
      :expression-engines="expressionEngines"
      :can-create-group="can.createGroup"
      :store-group-url="urls.storeGroup"
      :submit-label="t.create_and_open"
    />
  </div>
</template>
