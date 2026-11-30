// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'

const state = vi.hoisted(() => ({
    page: { flash: { success: 'Form saved as version 2.' } } as { flash?: Record<string, unknown> },
    listener: null as null | ((event: { detail: { flash: Record<string, unknown> } }) => void),
    success: [] as string[],
    error: [] as string[],
}))

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => state.page,
    router: {
        on: (_name: string, listener: typeof state.listener) => {
            state.listener = listener

            return () => undefined
        },
    },
}))

vi.mock('@fapost/ui/components/sonner', () => ({
    toast: {
        success: (message: string) => state.success.push(message),
        error: (message: string) => state.error.push(message),
    },
}))

import { useFlashToasts } from './flash'

describe('useFlashToasts', () => {
    it('shows the page flash and every later flash event once, from Inertia flash data rather than props', () => {
        mount(defineComponent({ setup: () => { useFlashToasts(); return () => h('div') } }))

        const later = { success: 'Form saved as version 3.' }
        state.listener?.({ detail: { flash: later } })
        state.listener?.({ detail: { flash: later } })
        state.listener?.({ detail: { flash: { error: 'Refused.' } } })

        expect(state.success).toEqual(['Form saved as version 2.', 'Form saved as version 3.'])
        expect(state.error).toEqual(['Refused.'])
    })
})
