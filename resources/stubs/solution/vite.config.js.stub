// The console UI bundle in dist/, built with FaPost's Vite preset: it keeps vue, @inertiajs/vue3 and the kit external
// for the console's import map, and writes dist/fapost-ui.json (docs.fapost.in/extending/console-ui).
// The Solution id comes from composer.json (`extra.fapost.id`).
import fapostSolution from '@fapost/vite-plugin-solution'
import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vite'

export default defineConfig({
    plugins: [
        vue(),
        fapostSolution({
            pages: { Home: 'resources/js/pages/Home.vue' },
        }),
    ],
})
