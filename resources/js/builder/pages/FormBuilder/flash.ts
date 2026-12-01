import { onBeforeUnmount, toRaw } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { toast } from '@fapost/ui/components/sonner'
import type { FormFlash } from './types'

/**
 * Shows Inertia's flash data (`Inertia::flash('success', ...)` on the server) as the kit's toasts. Inertia keeps it
 * apart from the props (`page.flash`) and announces it with its `flash` event once per response that carries some: the
 * page's own flash is read once on setup, the event covers every visit after it, and the set of shown objects keeps one
 * flash from showing twice. The console shell does the same for its pages; the builder cannot import it.
 */
export function useFlashToasts(): void {
    const shown = new WeakSet<object>()

    function show(flash: FormFlash | null | undefined): void {
        if (!flash || shown.has(toRaw(flash))) {
            return
        }

        shown.add(toRaw(flash))

        if (typeof flash.error === 'string' && flash.error !== '') {
            toast.error(flash.error)
        }

        if (typeof flash.success === 'string' && flash.success !== '') {
            toast.success(flash.success)
        }
    }

    show((usePage() as { flash?: FormFlash }).flash)

    const stop = router.on('flash', (event) => show(event.detail.flash as FormFlash))

    onBeforeUnmount(stop)
}
