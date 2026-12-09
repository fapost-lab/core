<script setup lang="ts">
import { onMounted, ref } from 'vue'

/**
 * The title and the body a form screen shows instead of the form: that it was sent, or why it cannot be answered. Both
 * screens draw it, the hosted page and the Telegram Mini App; each gives the colors and the spacing by `class`, and an
 * optional `icon` slot goes above the title.
 *
 * It replaces the form, and with it the focused button: it is a status for screen readers, and takes the focus to its
 * heading so the contact is not left on the page's body.
 */
defineProps<{ title: string; body: string }>()

const heading = ref<HTMLElement | null>(null)

onMounted(() => heading.value?.focus())
</script>

<template>
    <section class="text-center" role="status">
        <slot name="icon" />
        <h1 ref="heading" tabindex="-1" class="text-xl font-semibold outline-none">{{ title }}</h1>
        <p class="mt-2 text-sm opacity-70">{{ body }}</p>
    </section>
</template>
