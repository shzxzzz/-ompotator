<script setup lang="ts">
import { Label } from "@/components/ui/label";
defineProps<{ id: string; label: string; error?: string; hint?: string }>();
</script>
<template>
  <div class="form-field" :data-invalid="error ? true : undefined">
    <Label :for="id">{{ label }}</Label><slot />
    <p
      :id="`${id}-help`"
      class="field-help"
      :class="{ 'field-error': error }"
      :role="error ? 'alert' : undefined"
    >
      {{ error || hint || "\u00a0" }}
    </p>
  </div>
</template>
