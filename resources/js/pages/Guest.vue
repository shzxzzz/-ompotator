<script setup lang="ts">
import { Head, useForm, usePoll } from "@inertiajs/vue3";
import { computed, ref, watch } from "vue";
import StudentAttendance from "@/components/StudentAttendance.vue";
import type { LiveConfig } from "@/lib/useAttendance";
import Brand from "@/components/Brand.vue";
import { Button } from "@/components/ui/button";
const props = defineProps<{
  room: { live: LiveConfig; title: string; groups: string[]; mode: string; date: string };
  canReadResults: boolean;
  state: string;
  ticket: number | null;
  me: { name: string; group: string } | null;
  roster: { id: number; name_snapshot: string; group_snapshot: string }[];
}>();
const listed = props.room.mode === "roster",
  manual = ref(!listed);
const form = useForm({
  group: props.room.groups.length === 1 ? props.room.groups[0] : "",
  name: "",
  seat: null as null | number,
  restore: false,
});
const choices = computed(() => props.roster.filter((s) => s.group_snapshot === form.group));
function submit() {
  form.post(location.pathname);
}
const { start, stop } = usePoll(
  4000,
  { only: ["state", "me", "ticket", "roster"] },
  { autoStart: false },
);
watch(
  () => props.state,
  (s) => {
    if (s === "pending") start();
    else stop();
  },
  { immediate: true },
);
</script>
<template>
  <Head :title="room.title" />
  <main class="guest stack" :class="{ 'student-page': me || canReadResults }">
    <Brand :href="$page.url" />
    <header :class="me || canReadResults ? 'student-heading' : 'ticket'">
      <div>
        <h1>{{ room.title }}</h1>
        <p>{{ room.date }}</p>
      </div>
      <div v-if="me">
        <strong>{{ me.name }}</strong>
        <p>{{ me.group }} · Вы в комнате</p>
      </div>
    </header>
    <template v-if="state === 'closed'">
      <StudentAttendance v-if="canReadResults" :config="room.live" ended />
      <p v-else>Занятие завершено. Вход закрыт.</p>
    </template>
    <p v-else-if="state === 'revoked'">
      Эта сессия недействительна. Участие перенесено в другой браузер.
    </p>
    <div v-else-if="state === 'pending'" class="notice" role="status">
      Назовите преподавателю номер запроса <b>№ {{ ticket }}</b>. Ожидаем подтверждения переноса в
      течение 10 минут.
    </div>
    <template v-else-if="me">
      <StudentAttendance :config="room.live" />
    </template>
    <form v-else class="stack" @submit.prevent="submit">
      <h2>Вход на занятие</h2>
      <p v-if="state === 'rejected'">Перенос отклонён. Проверьте выбранное имя.</p>
      <p v-if="state === 'expired'">Время ожидания или срок сессии истёк. Войдите снова.</p>
      <label
        >Группа<select v-if="listed" required v-model="form.group" @change="form.seat = null">
          <option disabled value="">Выберите группу</option>
          <option v-for="g in room.groups" :key="g">{{ g }}</option></select
        ><input v-else required maxlength="80" v-model="form.group" list="groups"
      /></label>
      <datalist id="groups"><option v-for="g in room.groups" :key="g">{{ g }}</option></datalist>
      <label v-if="!manual"
        >ФИО<select required v-model="form.seat">
          <option disabled :value="null">Выберите себя</option>
          <option v-for="(s, i) in choices" :key="s.id" :value="s.id">
            {{ i + 1 }}. {{ s.name_snapshot }}
          </option>
        </select></label
      >
      <label v-else
        >ФИО<input required v-model="form.name" maxlength="180" autocomplete="name"
      /></label>
      <label v-if="listed" class="choice"
        ><input
          type="checkbox"
          v-model="manual"
          @change="
            form.seat = null;
            form.restore = false;
          "
        />Меня нет в списке</label
      >
      <label v-if="manual" class="choice"
        ><input type="checkbox" v-model="form.restore" />Перенести моё участие с другого
        устройства</label
      >
      <p role="alert">{{ Object.values(form.errors)[0] }}</p>
      <Button :disabled="form.processing || (!manual && !form.seat)">{{
        form.restore ? "Запросить перенос" : "Войти в комнату"
      }}</Button>
    </form>
  </main>
</template>
