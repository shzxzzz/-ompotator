<script setup lang="ts">
import { Link } from "@inertiajs/vue3";
import { APP_NAME } from "@/branding";
withDefaults(defineProps<{ href?: string }>(), { href: "/classrooms" });
</script>
<template>
  <Link :href="href" class="brand" :aria-label="`${APP_NAME}, на главную`">
    <svg viewBox="0 0 32 32" aria-hidden="true" focusable="false">
      <path d="M20.5 7.5a11 11 0 1 0 0 17" />
      <circle cx="24" cy="16" r="4.5" />
    </svg>
    <span>{{ APP_NAME }}</span>
  </Link>
</template>
