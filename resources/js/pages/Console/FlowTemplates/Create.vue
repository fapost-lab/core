<script lang="ts">
import { AppShell } from '@console/shell'

export default { layout: AppShell }
</script>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import { Plus } from '@lucide/vue'
import { Button } from '@fapost/ui/components/button'
import { FormField } from '@fapost/ui/components/form-field'
import { FormSection } from '@fapost/ui/components/form-section'
import { Input } from '@fapost/ui/components/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@fapost/ui/components/select'
import { Textarea } from '@fapost/ui/components/textarea'
import NewGroupDialog from '../ContentGroups/NewGroupDialog.vue'
import type { ContentGroupOption } from '../ContentGroups/types'
import type { FlowTemplatesPageProps } from './types'

const props = defineProps<{
  groups: ContentGroupOption[]
  can: { createGroup: boolean }
  urls: { index: string; submit: string; storeGroup: string }
}>()

// A select item cannot hold an empty value, so "no group" is a value of its own.
const NO_GROUP = '__none'

const page = usePage<FlowTemplatesPageProps>()
const t = computed(() => page.props.translations.console.flow_templates)
const common = computed(() => page.props.translations.console.form)

const form = useForm<{ name: string; content_group_id: string | null; description: string }>({ name: '', content_group_id: null, description: '' })

const groupValue = computed({
  get: () => form.content_group_id ?? NO_GROUP,
  set: (value: string) => {
    form.content_group_id = value === NO_GROUP ? null : value
  },
})

const newGroupOpen = ref(false)

// The server validates; its errors show under the fields. Success ends in the builder, a full navigation.
function submit(): void {
  form.post(props.urls.submit, { preserveScroll: true })
}
</script>

<template>
  <Head :title="t.create_title" />

  <div class="flex w-full flex-col gap-5">
    <h1 class="font-display text-[28px] leading-tight font-semibold">{{ t.create_title }}</h1>

    <form class="flex flex-col gap-5" novalidate @submit.prevent="submit">
      <FormSection :title="t.sections.general.title" :description="t.sections.general.description">
        <FormField id="name" :label="t.fields.name" :error="form.errors.name" v-slot="{ invalid, describedBy }">
          <Input id="name" v-model="form.name" name="name" required maxlength="255" autocomplete="off" :aria-invalid="invalid" :aria-describedby="describedBy" />
        </FormField>

        <FormField id="content_group_id" :label="t.fields.group" :error="form.errors.content_group_id" v-slot="{ invalid, describedBy }">
          <div class="flex items-center gap-2">
            <Select v-model="groupValue">
              <SelectTrigger id="content_group_id" class="w-full" :aria-invalid="invalid" :aria-describedby="describedBy">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem :value="NO_GROUP">{{ t.fields.group_none }}</SelectItem>
                <SelectItem v-for="group in groups" :key="group.id" :value="group.id">{{ group.name }}</SelectItem>
              </SelectContent>
            </Select>
            <Button v-if="can.createGroup" type="button" variant="outline" class="shrink-0" @click="newGroupOpen = true">
              <Plus aria-hidden="true" />
              {{ t.new_group }}
            </Button>
          </div>
        </FormField>

        <FormField id="description" :label="t.fields.description" :error="form.errors.description" v-slot="{ invalid, describedBy }">
          <Textarea id="description" v-model="form.description" name="description" rows="3" :aria-invalid="invalid" :aria-describedby="describedBy" />
        </FormField>
      </FormSection>

      <div class="flex items-center gap-2">
        <Button type="submit" :disabled="form.processing">{{ form.processing ? common.saving : t.create_and_open }}</Button>
        <Button as-child variant="ghost">
          <Link :href="urls.index">{{ common.cancel }}</Link>
        </Button>
      </div>
    </form>

    <NewGroupDialog v-if="can.createGroup" v-model:open="newGroupOpen" :submit-url="urls.storeGroup" @created="(id) => (groupValue = id)" />
  </div>
</template>
