import type { DefineComponent } from 'vue';
import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { createPinia } from 'pinia';

createInertiaApp({
    // The flow builder's pages load with the app, as before. The form editor's (FormBuilder/) load on their own, so the
    // flow builder page carries none of their styles; the flow builder's component styles, all scoped, still come with
    // the app to the form page, where they match nothing.
    resolve: (name) => {
        const flowPages = import.meta.glob<{ default: DefineComponent }>('./pages/FlowBuilder/**/*.vue', { eager: true });
        const formPages = import.meta.glob<{ default: DefineComponent }>('./pages/FormBuilder/**/*.vue');

        return flowPages[`./pages/${name}.vue`] ?? formPages[`./pages/${name}.vue`]?.();
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(createPinia())
            .mount(el);
    },
});
