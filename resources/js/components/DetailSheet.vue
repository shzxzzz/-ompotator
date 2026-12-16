<script setup lang="ts">
import { ref } from "vue";
import { ChevronRight, X } from "@lucide/vue";
import { Button } from "@/components/ui/button";
defineProps<{ title: string; compact?: boolean; subtitle?: string }>();
const dialog = ref<HTMLDialogElement>(),
  body = ref<HTMLElement>(),
  active = ref(false);
function open() {
  active.value = true;
  dialog.value?.showModal();
  if (body.value) body.value.scrollTop = 0;
}
function close() {
  dialog.value?.close();
}
defineExpose({ open, close });
</script>
<template>
  <slot name="trigger" :open="open">
    <button
      v-if="!$slots.trigger"
      type="button"
      class="detail-link detail-trigger"
      aria-haspopup="dialog"
      @click="open"
    >
      {{ title }}<ChevronRight :size="16" />
    </button>
  </slot>
  <dialog
    class="sheet detail-sheet"
    :class="{ compact }"
    ref="dialog"
    :aria-label="title"
    @close="active = false"
  >
    <header>
      <div>
        <h2>{{ title }}</h2>
        <small v-if="subtitle">{{ subtitle }}</small>
      </div>
      <Button variant="ghost" type="button" size="icon" aria-label="Закрыть" @click="close"
        ><X
      /></Button>
    </header>
    <div ref="body" class="detail-body"><slot :close="close" :active="active" /></div>
  </dialog>
</template>
