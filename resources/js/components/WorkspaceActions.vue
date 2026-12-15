<script setup lang="ts">
import { ref, watch } from "vue";
import { Link, useForm } from "@inertiajs/vue3";
import { Plus, X, Upload } from "@lucide/vue";
import { Button } from "@/components/ui/button";
type Row = { line: number; name: string; group: string; duplicate: boolean; error: string | null };
const props = defineProps<{
  section: string;
  groups: { id: number; name: string }[];
  preview: { key: string; rows: Row[] } | null;
}>();
const dialog = ref<HTMLDialogElement>(),
  upload = ref(false);
const group = useForm({ name: "" }),
  room = useForm({ title: "", groups: [] as number[], mode: "free" }),
  file = useForm({ file: null as File | null }),
  save = useForm({ key: "", selected: [] as number[] });
const rows = ref<Row[]>([]);
watch(
  () => props.preview,
  (p) => {
    if (p) {
      rows.value = p.rows;
      save.key = p.key;
      save.selected = p.rows.filter((r) => !r.error && !r.duplicate).map((r) => r.line);
      save.clearErrors();
    }
  },
);
function show(importing = false) {
  upload.value = importing;
  rows.value = [];
  file.reset();
  file.clearErrors();
  save.clearErrors();
  dialog.value?.showModal();
}
function commit() {
  save.post("/roster/import", { onSuccess: () => dialog.value?.close() });
}
</script>
<template>
  <div class="tools">
    <Button v-if="section === 'groups'" variant="outline" @click="show(true)"
      ><Upload />Импорт XLSX</Button
    >
    <Button @click="show()"
      ><Plus />{{ section === "groups" ? "Новая группа" : "Новое занятие" }}</Button
    >
  </div>
  <dialog
    ref="dialog"
    class="sheet"
    :class="{ preview: rows.length }"
    aria-labelledby="modal-heading"
  >
    <div class="spread">
      <h2 id="modal-heading">
        {{ upload ? "Импорт списка" : section === "groups" ? "Новая группа" : "Новое занятие" }}
      </h2>
      <Button variant="ghost" size="icon" aria-label="Закрыть" @click="dialog?.close()"
        ><X
      /></Button>
    </div>
    <template v-if="upload">
      <form class="stack" @submit.prevent="file.post('/roster/preview')">
        <p>Один лист, до 1000 записей и 2 МБ. Новые группы будут созданы при сохранении.</p>
        <a class="detail-link" href="/roster/example">Скачать образец XLSX</a>
        <label
          >Список студентов<input
            type="file"
            required
            accept=".xlsx"
            @change="
              file.file = ($event.target as HTMLInputElement).files?.[0] ?? null;
              rows = [];
            "
        /></label>
        <Button :disabled="file.processing">Проверить файл</Button>
      </form>
      <form v-if="rows.length" class="stack" @submit.prevent="commit">
        <p>Проверьте совпадения. Выберите тёзок, которых нужно добавить отдельно.</p>
        <label v-for="r in rows" :key="r.line" class="choice"
          ><input
            type="checkbox"
            v-model="save.selected"
            :disabled="!!r.error"
            :value="r.line"
          /><span
            >{{ r.line }}. {{ r.name }} · {{ r.group
            }}<strong class="field-error">{{
              r.error || (r.duplicate ? "Возможный дубликат" : "")
            }}</strong></span
          ></label
        >
        <Button :disabled="!save.selected.length || save.processing"
          >Добавить записи ({{ save.selected.length }})</Button
        >
      </form>
      <p v-if="file.errors.file || save.hasErrors" role="alert">
        {{ file.errors.file || Object.values(save.errors)[0] }}
      </p>
    </template>
    <form v-else-if="section === 'groups'" class="stack" @submit.prevent="group.post('/groups')">
      <label
        >Название группы<input
          required
          maxlength="80"
          placeholder="Например, ПИ-31"
          v-model="group.name"
      /></label>
      <p role="alert">{{ group.errors.name }}</p>
      <Button :disabled="group.processing">Создать группу</Button>
    </form>
    <form v-else-if="groups.length" class="stack" @submit.prevent="room.post('/classrooms')">
      <label
        >Название занятия<input
          required
          maxlength="150"
          placeholder="Например, Теория графов"
          v-model="room.title"
      /></label>
      <fieldset>
        <legend>Группы</legend>
        <label v-for="g in groups" :key="g.id" class="choice"
          ><input type="checkbox" :value="g.id" v-model="room.groups" />{{ g.name }}</label
        >
      </fieldset>
      <label
        >Вход студентов<select v-model="room.mode">
          <option value="free">Свободный ввод</option>
          <option value="roster">Выбор из списка</option>
        </select></label
      >
      <p role="alert">{{ Object.values(room.errors)[0] }}</p>
      <div class="tools">
        <Button type="button" variant="ghost" @click="dialog?.close()">Отмена</Button
        ><Button :disabled="room.processing">Создать комнату</Button>
      </div>
    </form>
    <div v-else class="stack">
      <p>Сначала добавьте группу для занятия.</p>
      <Link class="detail-link" href="/groups">Перейти к группам</Link>
    </div>
  </dialog>
</template>
