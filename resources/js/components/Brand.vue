<script setup lang="ts">
import { Link } from "@inertiajs/vue3";
import { APP_NAME } from "@/branding";
withDefaults(defineProps<{ href?: string }>(), { href: "/classrooms" });
</script>
<template>
  <Link :href="href" class="brand" :aria-label="`${APP_NAME}, на главную`">
    <svg
      viewBox="0 0 51 39"
      width="46"
      height="37"
      fill="none"
      stroke-width="7.5"
      stroke-linecap="round"
      aria-hidden="true"
    >
      <path stroke="#b48867" d="M27 8A14 14 0 1 0 27 31" />
      <circle cx="33.5" cy="19.5" r="13.4" stroke="#382d26" />
      <path stroke="#b48867" d="M20 5.7Q24 5.9 27.1 8.3" />
    </svg>
    <span>{{ APP_NAME }}</span>
  </Link>
</template>
