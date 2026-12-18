<script setup lang="ts">
import { ref } from "vue";
import { useForm } from "@inertiajs/vue3";
import { Pencil, Trash2, X, Plus, FolderOpen } from "@lucide/vue";
import { Button } from "@/components/ui/button";
const props = defineProps<{ topics: { id: number; name: string }[]; inline?: boolean }>();
const emit = defineEmits<{ created: [id: number] }>();
const dialog = ref<HTMLDialogElement>(),
  field = ref<HTMLInputElement>(),
  active = ref<number>();
const form = useForm({ name: "" });
function edit(id?: number) {
  form.clearErrors();
  active.value = id;
  form.name = props.topics.find((t) => t.id === id)?.name ?? "";
  field.value?.focus();
}
function open() {
  edit();
  dialog.value?.showModal();
  field.value?.focus();
}
defineExpose({ open });
function submit() {
  const name = form.name.trim(),
    creating = !active.value;
  form.submit(creating ? "post" : "patch", creating ? "/topics" : "/topics/" + active.value, {
    preserveScroll: true,
    onSuccess: (page) => {
      if (creating && props.inline) {
        const topics = page.props.topics as { name: string; id: number }[];
        const id = topics.find((t) => t.name === name)?.id;
        if (id) emit("created", id);
        dialog.value?.close();
      }
      edit();
    },
  });
}
function remove(id: number) {
  if (confirm("Удалить пустую тему?"))
    form.delete("/topics/" + id, { preserveScroll: true, onSuccess: () => edit() });
}
</script>
<template>
  <Button type="button" :variant="inline ? 'ghost' : 'outline'" class="topic-trigger" @click="open"
    ><Plus v-if="inline" /><FolderOpen v-else />{{ inline ? "Добавить тему" : "Темы" }}</Button
  >
  <dialog class="sheet" ref="dialog" :aria-label="inline ? 'Новая тема' : 'Темы'">
    <div class="spread">
      <h2>{{ inline ? "Новая тема" : "Темы" }}</h2>
      <Button
        type="button"
        size="icon"
        variant="ghost"
        aria-label="Закрыть"
        @click="dialog?.close()"
        ><X
      /></Button>
    </div>
    <form class="stack" @submit.prevent="submit">
      <label
        >{{ active || inline ? "Название темы" : "Новая тема"
        }}<input
          ref="field"
          placeholder="Например, Наследование"
          v-model="form.name"
          maxlength="100"
          required
          autofocus
      /></label>
      <p v-if="form.errors.name" role="alert">{{ form.errors.name }}</p>
      <div class="tools">
        <Button v-if="active" type="button" variant="ghost" @click="edit()">Отмена</Button
        ><Button :disabled="form.processing">{{ active ? "Сохранить" : "Добавить тему" }}</Button>
      </div>
    </form>
    <template v-if="!inline">
      <div v-for="t in topics" :key="t.id" class="queue-row">
        <span class="flex-1 wrap-anywhere">{{ t.name }}</span>
        <button type="button" @click="edit(t.id)" :aria-label="'Изменить, ' + t.name">
          <Pencil />
        </button>
        <button type="button" @click="remove(t.id)" :aria-label="'Удалить, ' + t.name">
          <Trash2 />
        </button>
      </div>
    </template>
  </dialog>
</template>
