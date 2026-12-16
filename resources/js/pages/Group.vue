<script setup lang="ts">
import DetailSheet from "@/components/DetailSheet.vue";
import { Head, Link, useForm } from "@inertiajs/vue3";
import { ref } from "vue";
import AppShell from "@/layouts/AppShell.vue";
import { Button } from "@/components/ui/button";
const props = defineProps<{
  group: { id: number; name: string };
  students: { id: number; display_name: string }[];
}>();
const url = "/groups/" + props.group.id;
const rename = useForm({ name: props.group.name }),
  student = useForm({ name: "" }),
  editStudent = useForm({ name: "" }),
  editor = ref<InstanceType<typeof DetailSheet>>(),
  studentId = ref<number>();
function edit(s: { id: number; display_name: string }) {
  studentId.value = s.id;
  editStudent.name = s.display_name;
  editStudent.clearErrors();
  editor.value?.open();
}
function update() {
  editStudent.patch(url + "/students/" + studentId.value, {
    preserveScroll: true,
    onSuccess: () => editor.value?.close(),
  });
}
function submit() {
  student.post(url + "/students", {
    preserveScroll: true,
    onSuccess: () => {
      student.reset();
    },
  });
}
</script>
<template>
  <Head :title="group.name" /><AppShell>
    <Link href="/groups">← Группы</Link>
    <div class="spread">
      <h1>{{ group.name }}</h1>
      <span>В списке — {{ students.length }}</span>
    </div>
    <DetailSheet title="Изменить название" compact v-slot="{ close }">
      <form
        class="stack"
        @submit.prevent="rename.patch(url, { preserveScroll: true, onSuccess: () => close() })"
      >
        <label>Название группы<input required maxlength="80" v-model="rename.name" /></label>
        <p role="alert">{{ rename.errors.name }}</p>
        <Button :disabled="rename.processing">Сохранить</Button>
      </form>
    </DetailSheet>
    <DetailSheet ref="editor" title="Изменить запись" compact>
      <template #trigger></template>
      <form class="stack" @submit.prevent="update">
        <label>ФИО<input required maxlength="180" v-model="editStudent.name" /></label>
        <p role="alert">{{ editStudent.errors.name }}</p>
        <div class="tools">
          <Button :disabled="editStudent.processing">Сохранить</Button
          ><Button variant="ghost" type="button" @click="editor?.close()">Отмена</Button>
        </div>
      </form>
    </DetailSheet>
    <div class="room-layout">
      <section>
        <div class="student-row spread" v-for="(s, i) in students" :key="s.id">
          <span>{{ i + 1 }}. {{ s.display_name }}</span
          ><Button variant="outline" @click="edit(s)">Изменить</Button>
        </div>
        <p v-if="!students.length">Пока в группе нет студентов.</p>
      </section>
      <form class="stack paper" @submit.prevent="submit">
        <h2>Добавить студента</h2>
        <label>ФИО<input required maxlength="180" v-model="student.name" /></label>
        <p role="alert">{{ student.errors.name }}</p>
        <Button :disabled="student.processing">Добавить</Button>
      </form>
    </div></AppShell
  >
</template>
