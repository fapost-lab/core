<script setup lang="ts">
import { computed, ref } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { interpolate } from '@fapost/ui/lib/utils'
import { formatUtc } from './utc'
import type { ShellPageProps } from './types'

/** The strips above the page: a platform-support session, and the notice the tenant's access mode carries. */
const page = usePage<ShellPageProps>()

const t = computed(() => page.props.translations.console)
const support = computed(() => page.props.supportAccess)
const onboardingPending = computed(() => page.props.onboarding?.pending === true)
const lateSteps = computed(() => page.props.onboardingLateSteps?.steps ?? [])
const canAct = computed(() => page.props.onboardingLateSteps?.canAct === true)
const notice = computed(() => page.props.accessState.notice)
const deletion = computed(() => page.props.workspaceDeletionBanner ?? null)
const cancelling = ref(false)
const stopped = computed(() => page.props.accessState.mode === 'stopped')

function cancelDeletion(): void {
  if (deletion.value === null || cancelling.value) {
    return
  }

  router.post(deletion.value.cancelUrl, {}, { preserveScroll: true, onFinish: () => (cancelling.value = false), onStart: () => (cancelling.value = true) })
}
</script>

<template>
  <div v-if="support" role="status" class="bg-warning text-warning-foreground flex flex-wrap items-center justify-center gap-3 px-4 py-2 text-sm">
    <span>{{ interpolate(t.support.banner, { name: support.operatorName, email: support.operatorEmail }) }}</span>
    <!-- A plain form post: leaving ends the session and lands on the sign-in page, a full page load. -->
    <form method="POST" :action="page.props.shell.supportLeaveUrl" class="m-0">
      <input type="hidden" name="_token" :value="page.props.csrf_token" />
      <button type="submit" class="rounded border border-current px-2.5 py-0.5 text-sm hover:opacity-80">
        {{ t.support.leave }}
      </button>
    </form>
  </div>

  <div v-if="deletion" role="status" class="bg-danger text-danger-foreground flex flex-wrap items-center justify-center gap-3 px-4 py-2 text-sm" data-test="workspace-deletion-banner">
    <span>{{ interpolate(t.workspace_deletion.banner, { time: formatUtc(deletion.startsAt, page.props.locale), name: deletion.requestedBy }) }}</span>
    <a :href="deletion.exportUrl" class="underline underline-offset-4" data-test="workspace-deletion-export">{{ t.workspace_deletion.export }}</a>
    <button type="button" class="rounded border border-current px-2.5 py-0.5 text-sm hover:opacity-80" :disabled="cancelling" @click="cancelDeletion">
      {{ cancelling ? t.workspace_deletion.cancelling : t.workspace_deletion.cancel }}
    </button>
  </div>

  <div v-if="onboardingPending" role="status" class="bg-info text-info-foreground flex flex-wrap items-center justify-center gap-3 px-4 py-2 text-sm">
    <span>{{ t.onboarding.support_banner }}</span>
  </div>

  <div
    v-for="step in lateSteps"
    :key="step.key"
    role="status"
    class="bg-info text-info-foreground flex flex-wrap items-center justify-center gap-3 px-4 py-2 text-sm"
    data-test="onboarding-late-step"
  >
    <template v-if="canAct">
      <span>{{ interpolate(t.onboarding.late.banner, { step: t.onboarding.steps[step.key]?.title ?? step.key }) }}</span>
      <a :href="step.url" class="underline underline-offset-4">{{ t.onboarding.late.action }}</a>
    </template>
    <span v-else>{{ t.onboarding.late.waiting }}</span>
  </div>

  <div
    v-if="notice"
    role="status"
    :class="[
      'flex flex-wrap items-center justify-center gap-3 px-4 py-2 text-sm',
      stopped ? 'bg-danger text-danger-foreground' : 'bg-info text-info-foreground',
    ]"
  >
    <span class="font-medium">{{ notice.title }}</span>
    <span v-if="notice.message">{{ notice.message }}</span>
    <a v-if="notice.actionUrl && notice.actionLabel" :href="notice.actionUrl" class="underline underline-offset-4">
      {{ notice.actionLabel }}
    </a>
  </div>
</template>
