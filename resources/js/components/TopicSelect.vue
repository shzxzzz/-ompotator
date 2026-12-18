<script setup lang="ts">
import { ref } from "vue";
import TopicManager from "@/components/TopicManager.vue";
import type { Topic } from "@/lib/bank";

defineProps<{ topics: Topic[]; all?: boolean }>();
const value = defineModel<number>({ required: true });
const manager = ref<InstanceType<typeof TopicManager>>();

function select(event: Event) {
  const field = event.target as HTMLSelectElement;
  if (field.value === "new") {
    field.value = String(value.value);
    manager.value?.open();
    return;
  }
  value.value = Number(field.value);
}
</script>

<template>
  <div>
    <div class="topic-line">
      <label for="topic">{{ all ? "Фильтр по теме" : "Тема" }}</label>
      <TopicManager ref="manager" inline :topics="topics" @created="value = $event" />
    </div>
    <select id="topic" :value="value" @change="select">
      <option :disabled="!all" value="0">{{ all ? "Все темы" : "Выберите тему" }}</option>
      <option v-for="topic in topics" :key="topic.id" :value="topic.id">{{ topic.name }}</option>
      <option value="new">+ Добавить тему</option>
    </select>
  </div>
</template>
