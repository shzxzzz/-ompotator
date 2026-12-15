import { defineConfig } from "vite-plus";
import vue from "@vitejs/plugin-vue";
import tailwindcss from "@tailwindcss/vite";
import laravel from "laravel-vite-plugin";
import path from "node:path";

export default defineConfig({
  plugins: [
    laravel({ input: ["resources/css/app.css", "resources/js/app.ts"], refresh: true }),
    tailwindcss(),
    vue(),
  ],
  resolve: { alias: { "@": path.resolve(import.meta.dirname, "resources/js") } },
  server: { host: "127.0.0.1" },
});
