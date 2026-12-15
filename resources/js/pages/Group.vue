<script setup lang="ts">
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
  editing = ref<number | null>(null);
function cancel() {
  editing.value = null;
  student.reset();
  student.clearErrors();
}
function submit() {
  const options = { onSuccess: cancel };
  if (editing.value) student.patch(url + "/students/" + editing.value, options);
  else student.post(url + "/students", options);
}
</script>
<template>
  <Head :title="group.name" /><AppShell>
    <Link href="/groups">← Группы</Link>
    <div class="spread">
      <h1>{{ group.name }}</h1>
      <span>В списке — {{ students.length }}</span>
    </div>
    <details>
      <summary>Изменить название</summary>
      <form class="stack" @submit.prevent="rename.patch(url)">
        <label>Название группы<input required maxlength="80" v-model="rename.name" /></label>
        <p role="alert">{{ rename.errors.name }}</p>
        <Button :disabled="rename.processing">Сохранить</Button>
      </form>
    </details>
    <div class="room-layout">
      <section>
        <div class="student-row spread" v-for="(s, i) in students" :key="s.id">
          <span>{{ i + 1 }}. {{ s.display_name }}</span
          ><Button
            variant="outline"
            @click="
              editing = s.id;
              student.name = s.display_name;
              student.clearErrors();
              ($refs.field as HTMLInputElement).focus();
            "
            >Изменить</Button
          >
        </div>
        <p v-if="!students.length">Пока в группе нет студентов.</p>
      </section>
      <form class="stack paper" @submit.prevent="submit">
        <h2>{{ editing ? "Изменить запись" : "Добавить студента" }}</h2>
        <label>ФИО<input ref="field" required maxlength="180" v-model="student.name" /></label>
        <p role="alert">{{ student.errors.name }}</p>
        <Button :disabled="student.processing">{{ editing ? "Сохранить" : "Добавить" }}</Button
        ><Button v-if="editing" variant="ghost" type="button" @click="cancel">Отмена</Button>
      </form>
    </div></AppShell
  >
</template>
