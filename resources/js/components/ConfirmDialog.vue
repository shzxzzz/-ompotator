<script setup lang="ts">
import {
  AlertDialogRoot,
  AlertDialogPortal,
  AlertDialogOverlay,
  AlertDialogContent,
  AlertDialogTitle,
  AlertDialogDescription,
  AlertDialogCancel,
  AlertDialogAction,
  AlertDialogTrigger,
} from "reka-ui";
import { Button } from "@/components/ui/button";
withDefaults(
  defineProps<{
    title: string;
    description: string;
    confirmLabel?: string;
    destructive?: boolean;
  }>(),
  { confirmLabel: "Подтвердить", destructive: false },
);
const open = defineModel<boolean>("open", { default: false });
const emit = defineEmits<{ confirm: []; cancel: [] }>();
</script>
<template>
  <AlertDialogRoot v-model:open="open">
    <AlertDialogTrigger v-if="$slots.trigger" as-child><slot name="trigger" /></AlertDialogTrigger>
    <AlertDialogPortal>
      <AlertDialogOverlay class="dialog-overlay" />
      <AlertDialogContent class="confirm-dialog">
        <AlertDialogTitle as="h2">{{ title }}</AlertDialogTitle>
        <AlertDialogDescription>{{ description }}</AlertDialogDescription>
        <div class="dialog-actions">
          <AlertDialogCancel as-child
            ><Button variant="outline" @click="emit('cancel')">Отмена</Button></AlertDialogCancel
          >
          <AlertDialogAction as-child
            ><Button :variant="destructive ? 'destructive' : 'default'" @click="emit('confirm')">{{
              confirmLabel
            }}</Button></AlertDialogAction
          >
        </div>
      </AlertDialogContent>
    </AlertDialogPortal>
  </AlertDialogRoot>
</template>
