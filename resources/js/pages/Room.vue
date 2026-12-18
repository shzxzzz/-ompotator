<script setup lang="ts">
import { Head, Link, router } from "@inertiajs/vue3";
import { computed, ref, watch } from "vue";
import { useAttendance, type LiveConfig } from "@/lib/useAttendance";
import {
  Check,
  CirclePlay,
  CircleStop,
  Search,
  UserRoundCheck,
  Link2,
  UsersRound,
  CalendarDays,
  Clock3,
} from "@lucide/vue";
import TestPanel from "@/components/TestPanel.vue";
import QueuePanel from "@/components/QueuePanel.vue";
import AppShell from "@/layouts/AppShell.vue";
import { Button } from "@/components/ui/button";
const props = defineProps<{
  room: {
    live: LiveConfig;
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
const finishing = ref(false),
  removing = ref(false);
const dialog = ref<HTMLDialogElement>(),
  copied = ref(false);
const {
  state,
  testError,
  sendQuick,
  quickError,
  sendTest,
  queueBusy,
  queueError,
  sendQueue,
  connection,
  saving,
  online,
  problem,
  save,
  refresh,
} = useAttendance(props.room.live, props.room.closed, () => finishing.value || removing.value);

function removeArchive() {
  if (
    removing.value ||
    !window.confirm(
      "Удалить занятие «" +
        props.room.title +
        "» из архива? Посещаемость, ответы и результаты всех студентов будут удалены без возможности отмены.",
    )
  )
    return;
  removing.value = true;
  router.delete("/classrooms/" + props.room.id, {
    data: { confirmed: true },
    onFinish: () => {
      removing.value = false;
    },
  });
}

function finish() {
  if (
    finishing.value ||
    !online.value ||
    !window.confirm(
      "Завершить занятие? Вход и отметка закроются, очередь очистится. В тестах и быстрых вопросах зафиксируются только сохранённые ответы. Отменить это действие нельзя.",
    )
  )
    return;
  finishing.value = true;
  router.post(
    "/classrooms/" + props.room.id + "/finish",
    { confirmed: true },
    {
      preserveState: false,
      onFinish: () => {
        finishing.value = false;
      },
    },
  );
}
const panel = ref("attendance");
const search = ref(""),
  filter = ref("all");
const listView = ref(false);
const allRows = computed(() => state.value?.rows ?? []);
const separateList = computed(
  () => props.room.mode === "free" && allRows.value.some((p) => p.target === "seat"),
);
const rows = computed(() =>
  separateList.value
    ? allRows.value.filter((p) => (p.target === "seat") === listView.value)
    : allRows.value,
);
const count = computed(() => rows.value.filter((p) => p.present).length);
const visible = computed(() =>
  rows.value.filter(
    (p) =>
      (filter.value === "all" || (filter.value === "yes") === p.present) &&
      (p.name + " " + p.group).toLowerCase().includes(search.value.trim().toLowerCase()),
  ),
);
// Capture the full roster before Vue removes rows so the page keeps its scroll position.
const roster = ref<HTMLElement>();
const reservedHeight = ref<string>();
watch(
  () => filter.value !== "all" || !!search.value.trim(),
  (filtered) => {
    reservedHeight.value =
      filtered && roster.value
        ? `min(${roster.value.getBoundingClientRect().height}px, 100svh)`
        : undefined;
  },
);
const waiting = computed(() => state.value?.pending ?? props.pending);
function person(id: number) {
  return (
    allRows.value.find((r) => r.participant === id)?.name ??
    props.people.find((p) => p.id === id)?.name_snapshot
  );
}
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
    {
      preserveScroll: true,
      onSuccess: () => {
        void refresh();
      },
    },
  );
}
</script>
<template>
  <Head :title="room.title" /><AppShell :archive="room.closed">
    <div class="spread">
      <Link :href="room.closed ? '/archive' : '/classrooms'"
        >← {{ room.closed ? "Архив" : "Занятия" }}</Link
      >
      <Button v-if="!room.closed" variant="outline" :disabled="finishing || !online" @click="finish"
        >Завершить занятие</Button
      >
      <Button v-else variant="outline" :disabled="removing || !online" @click="removeArchive"
        >Удалить из архива</Button
      >
    </div>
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
    <section v-for="t in room.closed ? [] : waiting" :key="t.id" class="notice spread">
      <span
        >Перенос № {{ t.id }} · {{ person(t.participant_id) }}. Сверьте номер со студентом. Прежняя
        сессия завершится.</span
      >
      <div class="tools">
        <Button @click="decide(t.id, true)">Подтвердить</Button
        ><Button variant="outline" @click="decide(t.id, false)">Отклонить</Button>
      </div>
    </section>
    <TestPanel
      v-if="state?.tests"
      :tests="state.tests"
      :online="online"
      :error="testError"
      :send="sendTest"
      :refresh="refresh"
    />
    <TestPanel
      v-if="state?.quick"
      quick
      :tests="state.quick"
      :online="online"
      :error="quickError"
      :send="sendQuick"
      :refresh="refresh"
    />
    <nav v-if="!room.closed" class="room-tabs" aria-label="Раздел занятия">
      <button :aria-pressed="panel === 'attendance'" @click="panel = 'attendance'">
        Посещаемость
      </button>
      <button :aria-pressed="panel === 'queue'" @click="panel = 'queue'">
        Очередь · {{ state?.queue?.waiting?.length ?? 0 }}
      </button>
    </nav>
    <div class="room-layout" :class="{ 'show-queue': panel === 'queue', archived: room.closed }">
      <section class="journal">
        <div class="check-head">
          <h2><UserRoundCheck :size="21" />Посещаемость</h2>
          <div class="export-links">
            <small v-if="!room.closed || !online" role="status" :class="{ connected: online }">{{
              connection
            }}</small
            ><a
              v-for="format in ['xlsx', 'pdf']"
              :key="format"
              :href="'/classrooms/' + room.id + '/reports/attendance/' + format"
              :aria-label="'Посещаемость ' + format"
              >{{ format.toUpperCase() }}</a
            >
          </div>
        </div>
        <template v-if="state">
          <div v-if="separateList" class="stack">
            <label
              >Показать
              <select v-model="listView" class="rounded-lg border p-2">
                <option :value="false">Вошедшие в комнату</option>
                <option :value="true">Список группы</option>
              </select>
            </label>
            <small
              >При свободном входе отметки участников и ручные отметки в списке учитываются
              отдельно. Совпадения ФИО не объединяются.</small
            >
          </div>
          <div class="check-head summary">
            <div class="meter">
              <strong>{{ count }} <span>/ {{ rows.length }}</span></strong>
              <div>
                <small>Отметились</small>
                <div class="ticks" aria-hidden="true">
                  <i
                    v-for="i in Math.min(32, rows.length)"
                    :key="i"
                    :class="{
                      filled: i <= Math.round((count * Math.min(32, rows.length)) / rows.length),
                    }"
                  />
                </div>
              </div>
            </div>
            <Button
              v-if="!state.closed"
              :variant="state.open ? 'outline' : 'default'"
              :disabled="saving || !online"
              @click="save({ open: !state.open, epoch: state.epoch })"
              ><CircleStop v-if="state.open" /><CirclePlay v-else />{{
                state.open ? "Завершить отметку" : "Начать отметку"
              }}</Button
            >
          </div>
          <p v-if="problem" role="alert">{{ problem }}</p>
          <div class="check-filters">
            <label class="search-field"
              ><Search aria-hidden="true" /><input
                v-model="search"
                type="search"
                aria-label="Поиск по ФИО или группе"
                placeholder="Найти студента" /></label
            ><select v-model="filter" aria-label="Фильтр отметок">
              <option value="all">Все студенты</option>
              <option value="yes">Отметились</option>
              <option value="no">Без отметки</option>
            </select>
          </div>
          <div ref="roster" class="journal-list" :style="{ minHeight: reservedHeight }">
            <p class="empty-state" v-if="!visible.length">
              {{
                rows.length
                  ? "Никого не нашли. Измените поиск или фильтр."
                  : "Покажите студентам QR-код или отправьте ссылку."
              }}
            </p>
            <div v-for="p in visible" :key="p.target + p.id" class="journal-row">
              <span class="initials" aria-hidden="true">{{
                p.name
                  .split(" ")
                  .slice(0, 2)
                  .map((s) => s.charAt(0))
                  .join("")
                  .toUpperCase()
              }}</span>
              <div class="journal-name">
                {{ p.name
                }}<small
                  >{{ p.group }}<template v-if="p.extra"> · Нет в списке</template
                  ><template v-if="p.duplicate"> · Возможный дубликат № {{ p.id }}</template
                  ><template v-if="separateList && listView"> · По списку</template
                  ><template v-else-if="room.closed">{{
                    p.participant ? " · Участник № " + p.participant : " · Не вошёл"
                  }}</template
                  ><template v-else-if="!p.participant"> · Не вошёл</template
                  ><template v-else>{{
                    p.recent ? " · На связи" : " · Давно нет связи"
                  }}</template></small
                >
              </div>
              <button
                class="mark"
                :disabled="saving || !online || state.closed"
                :aria-pressed="p.present"
                :title="p.present ? 'Снять отметку' : 'Поставить отметку'"
                :aria-label="(p.present ? 'Снять отметку, ' : 'Отметить, ') + p.name"
                @click="
                  save({ target: p.target, id: p.id, present: !p.present, revision: p.revision })
                "
              >
                <span><Check v-if="p.present" :size="15" /></span
                >{{ p.present ? "На паре" : "Нет отметки" }}
              </button>
              <time>{{ p.time ?? "—" }}</time>
            </div>
          </div>
        </template>
      </section>
      <aside v-if="!room.closed">
        <small v-if="!online || !state" role="status">{{ connection }}</small>
        <QueuePanel
          v-if="state?.queue"
          :q="state.queue"
          :busy="queueBusy || !online"
          :error="queueError"
          :send="sendQueue"
        />
      </aside>
    </div>
  </AppShell>
</template>
