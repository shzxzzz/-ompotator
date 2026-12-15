import { createInertiaApp } from "@inertiajs/vue3";
import { resolvePageComponent } from "laravel-vite-plugin/inertia-helpers";
import { createApp, h } from "vue";
import type { DefineComponent } from "vue";
import { APP_NAME } from "@/branding";

createInertiaApp({
  title: (title) => (title ? `${title} | ${APP_NAME}` : APP_NAME),
  resolve: (name) =>
    resolvePageComponent<DefineComponent>(
      `./pages/${name}.vue`,
      import.meta.glob<DefineComponent>("./pages/**/*.vue"),
    ),
  setup({ el, App, props, plugin }) {
    createApp({ render: () => h(App, props) })
      .use(plugin)
      .mount(el);
  },
  progress: { color: "#78543c" },
});
