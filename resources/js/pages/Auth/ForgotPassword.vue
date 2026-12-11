<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { Button } from '@fapost/ui/components/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@fapost/ui/components/card'
import { Input } from '@fapost/ui/components/input'
import { Label } from '@fapost/ui/components/label'

interface AuthTranslations {
  password_reset: {
    request: {
      title: string
      heading: string
      description: string
      email: string
      submit: string
      back: string
      sent_heading: string
      sent_hint: string
      resend: string
    }
    sent: string
  }
}

const props = defineProps<{ action: string; loginUrl: string }>()

const page = usePage<{ translations: { auth: AuthTranslations } }>()
const t = computed(() => page.props.translations.auth.password_reset.request)
// Inertia flash data, not a prop: it is not kept in the history, so Back does not bring the message back.
const status = computed(() => (page.flash as { success?: string } | undefined)?.success ?? null)

const form = useForm({
  email: '',
})

// Local state, not the flash: the answer is the same whatever the address is, so once the request went through the
// page only says where to look, and "send again" brings the form back with the address still in it.
const sent = ref(false)
const sentMessage = computed(() => status.value ?? page.props.translations.auth.password_reset.sent)

function submit(): void {
  form.post(props.action, {
    onSuccess: () => {
      sent.value = true
    },
  })
}

function sendAgain(): void {
  sent.value = false
}
</script>

<template>
  <Head :title="t.title" />

  <main class="bg-background text-foreground flex min-h-screen items-center justify-center p-4">
    <Card v-if="sent" class="w-full max-w-sm">
      <CardHeader>
        <CardTitle>{{ t.sent_heading }}</CardTitle>
        <CardDescription role="status">{{ sentMessage }}</CardDescription>
      </CardHeader>
      <CardContent class="flex flex-col gap-4">
        <p class="text-muted-foreground text-sm">{{ t.sent_hint }}</p>

        <Button type="button" variant="outline" @click="sendAgain">{{ t.resend }}</Button>

        <Link :href="loginUrl" class="text-muted-foreground text-center text-sm underline-offset-4 hover:underline">{{ t.back }}</Link>
      </CardContent>
    </Card>

    <Card v-else class="w-full max-w-sm">
      <CardHeader>
        <CardTitle>{{ t.heading }}</CardTitle>
        <CardDescription>{{ t.description }}</CardDescription>
      </CardHeader>
      <CardContent>
        <form class="flex flex-col gap-4" @submit.prevent="submit">
          <div class="flex flex-col gap-2">
            <Label for="email">{{ t.email }}</Label>
            <Input
              id="email"
              v-model="form.email"
              type="email"
              autocomplete="username"
              autofocus
              required
              :aria-invalid="form.errors.email ? true : undefined"
            />
            <p v-if="form.errors.email" class="text-destructive text-sm" role="alert">{{ form.errors.email }}</p>
          </div>

          <Button type="submit" :disabled="form.processing">{{ t.submit }}</Button>

          <Link :href="loginUrl" class="text-muted-foreground text-center text-sm underline-offset-4 hover:underline">{{ t.back }}</Link>
        </form>
      </CardContent>
    </Card>
  </main>
</template>
