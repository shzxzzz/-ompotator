<script setup lang="ts">
import { Head, Link, router, usePoll } from "@inertiajs/vue3";
import { ref } from "vue";
import { Link2, UsersRound, CalendarDays, Clock3 } from "@lucide/vue";
import AppShell from "@/layouts/AppShell.vue";
import { Button } from "@/components/ui/button";
const props = defineProps<{
  room: {
    id: number;
    title: string;
    url: string;
    closed: boolean;
    groups: string[];
    date: string;
    mode: string;
  };
  qr: string;
  people: {
    id: number;
    name_snapshot: string;
    group_snapshot: string;
    added_manually: boolean;
    duplicate: boolean;
  }[];
  pending: { id: number; participant_id: number }[];
}>();
const dialog = ref<HTMLDialogElement>(),
  copied = ref(false);
usePoll(4000, { only: ["people", "pending", "room"] });
async function copy() {
  try {
    await navigator.clipboard.writeText(props.room.url);
    copied.value = true;
    setTimeout(() => (copied.value = false), 2500);
  } catch {
    dialog.value?.showModal();
  }
}
function decide(id: number, accept: boolean) {
  router.post(
    "/classrooms/" + props.room.id + "/transfer/" + id,
    { accept },
    { preserveScroll: true },
  );
}
</script>
<template>
  <Head :title="room.title" /><AppShell>
    <Link href="/classrooms">← Занятия</Link>
    <header class="page-heading ticket session">
      <div>
        <span class="live" :class="{ active: !room.closed }">{{
          room.closed ? "Занятие завершено" : "Занятие идёт"
        }}</span>
        <h1>{{ room.title }}</h1>
        <p class="room-meta">
          <span><UsersRound :size="17" />{{ room.groups.join(", ") }}</span
          ><span><CalendarDays :size="17" />{{ room.date.split(" ")[0] }}</span
          ><span><Clock3 :size="17" />{{ room.date.split(" ")[1] }}</span>
        </p>
      </div>
      <div class="graph" aria-hidden="true"></div>
      <div class="section-count" v-if="!room.closed">
        <button aria-label="Увеличить QR-код" @click="dialog?.showModal()">
          <img :src="qr" alt="QR-код занятия" /></button
        ><button class="copy" aria-label="Скопировать ссылку" @click="copy">
          <Link2 :size="16" />{{ copied ? "Скопировано" : "Ссылка" }}
        </button>
      </div>
    </header>
    <dialog class="sheet preview" ref="dialog" aria-label="Вход по QR-коду">
      <div class="spread">
        <h2>{{ room.title }}</h2>
        <Button variant="outline" @click="dialog?.close()">Закрыть</Button>
      </div>
      <img :src="qr" alt="QR-код занятия" class="qr-large" /><label
        >Ссылка для студентов<input
          readonly
          :value="room.url"
          @focus="($event.target as HTMLInputElement).select()"
      /></label>
      <p v-if="/^https?:\/\/(localhost|127\.0\.0\.1)(:|\/)/.test(room.url)">
        Ссылка работает на этом компьютере. Для телефона откройте кабинет через доступный ему адрес.
      </p>
    </dialog>
    <section v-for="t in room.closed ? [] : pending" :key="t.id" class="notice spread">
      <span
        >Перенос № {{ t.id }} · {{ people.find((p) => p.id === t.participant_id)?.name_snapshot }}.
        Сверьте номер со студентом. Прежняя сессия завершится.</span
      >
      <div class="tools">
        <Button @click="decide(t.id, true)">Подтвердить</Button
        ><Button variant="outline" @click="decide(t.id, false)">Отклонить</Button>
      </div>
    </section>
    <div class="room-layout">
      <section>
        <h2>Участники · {{ people.length }}</h2>
        <p v-if="!people.length" class="empty-state">
          Покажите студентам QR-код или отправьте ссылку.
        </p>
        <div v-for="p in people" :key="p.id" class="spread student-row">
          <span
            >{{ p.name_snapshot }} <small v-if="p.added_manually">Нет в списке</small> <small
              v-if="p.duplicate"
              >Возможный дубликат</small
            ></span
          ><span>{{ p.group_snapshot }}</span>
        </div>
      </section>
      <aside class="paper stack">
        <h2>На занятии</h2>
        <p>Вход {{ room.mode === "free" ? "со свободным вводом" : "по списку" }}</p>
        <p>Отметка закрыта</p>
        <p>Тест ещё не начат</p>
        <p>Быстрых вопросов нет</p>
        <p>Очередь закрыта</p>
      </aside>
    </div>
  </AppShell>
</template>
