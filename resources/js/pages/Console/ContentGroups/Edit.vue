<script lang="ts">
import { AppShell } from '@console/shell'

export default { layout: AppShell }
</script>

<script setup lang="ts">
import { computed } from 'vue'
import { Head, Link, usePage } from '@inertiajs/vue3'
import { Badge } from '@fapost/ui/components/badge'
import { FormSection } from '@fapost/ui/components/form-section'
import ContentGroupForm from './Form.vue'
import type { ContentGroupContents, ContentGroupsPageProps } from './types'

const props = defineProps<{
  group: { id: string; name: string }
  contents: ContentGroupContents
  urls: { index: string; submit: string }
}>()

const t = computed(() => usePage<ContentGroupsPageProps>().props.translations.console.content_groups)

// A count is a link to the list opened on this group, where the user may open one.
const kinds = computed(() => [
  { key: 'flows', label: t.value.contents.flows, count: props.contents.flows, url: props.contents.flowsUrl },
  { key: 'templates', label: t.value.contents.templates, count: props.contents.templates, url: props.contents.templatesUrl },
  { key: 'forms', label: t.value.contents.forms, count: props.contents.forms, url: props.contents.formsUrl },
])
</script>

<template>
  <Head :title="t.edit_title" />

  <div class="flex w-full flex-col gap-5">
    <h1 class="font-display text-[28px] leading-tight font-semibold">{{ t.edit_title }}</h1>

    <ContentGroupForm :key="group.id" :initial="group" method="put" :submit-url="urls.submit" :cancel-url="urls.index" />

    <FormSection :title="t.contents.title" :description="t.contents.description">
      <ul class="flex flex-col gap-2">
        <li v-for="kind in kinds" :key="kind.key" class="flex items-center justify-between gap-3">
          <Link v-if="kind.url" :href="kind.url" class="font-medium hover:underline">{{ kind.label }}</Link>
          <span v-else class="font-medium">{{ kind.label }}</span>
          <Badge variant="neutral">{{ kind.count }}</Badge>
        </li>
      </ul>
    </FormSection>
  </div>
</template>
