<script setup lang="ts">
import { computed, ref, watch, onMounted, onUnmounted } from "vue";
import { X, Check, ArrowLeft } from "@lucide/vue";
import { Button } from "@/components/ui/button";
import type { TestSender } from "@/lib/useAttendance";

type Detail = {
  id: number;
  position: number;
  text: string;
  type: string;
  value: string;
  reference: string | null;
  locked: boolean;
  score: string | null;
  manual: string | null;
};
type Student = {
  id: number;
  name: string;
  group: string;
  online: boolean;
  phase: string;
  answers: Detail[];
  answered?: number;
  progress?: string;
  points?: string;
  percent?: string;
};
type Report = {
  id: number;
  title: string;
  state: string;
  version: number;
  total: number;
  students: Student[];
  pending: number;
  finished: number;
  average: string | null;
};
const props = defineProps<{
  id: number;
  now: number;
  online: boolean;
  send: TestSender;
  error: string;
}>();
const emit = defineEmits<{ close: [] }>();
const dialog = ref<HTMLDialogElement>(),
  data = ref<Report>(),
  problem = ref(""),
  selected = ref<number>(),
  onlyPending = ref(false),
  busy = ref(false);
const scores = ref<Record<number, string>>({});
const current = computed(() => data.value?.students.find((s) => s.id === selected.value));
const waiting = (s: Student) => s.answers.some((a) => a.score === null);
const list = computed(
  () => data.value?.students.filter((s) => !onlyPending.value || waiting(s)) ?? [],
);
const published = computed(() => data.value?.state === "published");
let stopped = false,
  reading = false,
  again = false;
const controller = new AbortController();
async function load() {
  if (stopped || !props.online) return;
  if (reading) {
    again = true;
    return;
  }
  reading = true;
  try {
    const response = await fetch(location.pathname.replace(/\/$/, "") + "/reviews/" + props.id, {
      headers: { Accept: "application/json" },
      cache: "no-store",
      signal: AbortSignal.any([controller.signal, AbortSignal.timeout(8000)]),
    });
    if (!response.ok) throw Error();
    const report: Report = await response.json();
    if (stopped) return;
    data.value = report;
    if (!report.pending) onlyPending.value = false;
    problem.value = "";
  } catch {
    if (!stopped) problem.value = "Не удалось обновить ответы. Проверьте подключение.";
  } finally {
    reading = false;
    if (again) {
      again = false;
      void load();
    }
  }
}
onMounted(() => {
  dialog.value?.showModal();
  void load();
});
watch(
  () => props.now,
  () => void load(),
);
onUnmounted(() => {
  stopped = true;
  controller.abort();
});
async function submit(answer?: Detail) {
  if (!data.value || busy.value || !props.online) return;
  if (
    !answer &&
    !window.confirm("Опубликовать результаты? После публикации изменить оценки нельзя.")
  )
    return;
  busy.value = true;
  try {
    const result = await props.send({
      run: props.id,
      reviewVersion: data.value.version,
      ...(answer
        ? {
            action: "grade",
            answerId: answer.id,
            score: scores.value[answer.id] ?? answer.manual ?? "",
          }
        : { action: "publish", confirmed: true }),
    });
    if (result === "ok" && answer) delete scores.value[answer.id];
    await load();
  } finally {
    busy.value = false;
  }
}
const format = (value: string) => value.replace(".", ",").replace(/,00$/, "");
const label = (s: Student) =>
  s.phase === "missed"
    ? "Не начат"
    : s.phase === "running"
      ? "Проходит"
      : s.phase === "timeout"
        ? "Время истекло"
        : "Завершён";
</script>
<template>
  <dialog class="sheet review" ref="dialog" aria-label="Ответы студентов" @close="emit('close')">
    <header class="spread">
      <div>
        <small>{{
          published ? "Опубликовано" : data?.state === "closed" ? "Проверка" : "Наблюдение"
        }}</small>
        <h2>{{ data?.title ?? "Загрузка ответов…" }}</h2>
      </div>
      <Button variant="ghost" size="icon" aria-label="Закрыть ответы" @click="dialog?.close()"
        ><X
      /></Button>
    </header>
    <p v-if="problem || error || !online" role="alert">
      {{ problem || error || "Нет связи. Показаны последние данные." }}
    </p>
    <template v-if="data">
      <div class="review-stats">
        <div><small>Завершили</small><strong>{{ data.finished }}</strong></div>
        <div>
          <small>Не начали</small
          ><strong>{{ data.students.filter((s) => s.phase === "missed").length }}</strong>
        </div>
        <div>
          <small>{{ published ? "Средний результат" : "Среднее · предварительно" }}</small
          ><strong>{{ data.average === null ? "—" : format(data.average) + "%" }}</strong>
        </div>
      </div>
      <div class="review-tools spread">
        <button
          class="detail-link"
          :aria-pressed="onlyPending"
          :disabled="!data.pending"
          @click="
            onlyPending = !onlyPending;
            selected = undefined;
          "
        >
          {{ onlyPending ? "Все студенты" : "Ожидают проверки · " + data.pending }}
        </button>
        <Button
          v-if="data.state === 'closed'"
          :disabled="busy || !online || !!data.pending"
          @click="submit()"
          >Опубликовать результаты</Button
        >
        <small v-else-if="!published">Публикация доступна после завершения приёма.</small>
      </div>
      <div class="review-grid" :class="{ inspecting: current }">
        <div class="review-people">
          <p v-if="!list.length" class="editor-hint">Участников пока нет.</p>
          <button
            v-for="s in list"
            :key="s.id"
            @click="selected = s.id"
            :aria-pressed="selected === s.id"
          >
            <strong>{{ s.name }}</strong
            ><small>{{ s.group }} · {{ s.online ? "На связи" : "Нет связи" }} · № {{ s.id }}</small>
            <small
              >{{ label(s)
              }}<template v-if="s.progress"> · Выполнено {{ format(s.progress) }}%</template></small
            >
            <span v-if="waiting(s)">Ожидает проверки</span>
          </button>
        </div>
        <div class="review-detail" :key="selected">
          <template v-if="current">
            <button class="editor-back" @click="selected = undefined"><ArrowLeft />К списку</button>
            <h3>{{ current.name }}</h3>
            <p v-if="current.phase === 'missed'">Тест ещё не начат.</p>
            <p v-else-if="current.percent && current.points">
              {{ published ? "Итог" : "Предварительно" }} · {{ format(current.points) }} из
              {{ data.total }} · {{ format(current.percent) }}%
            </p>
            <article v-for="a in current.answers" :key="a.id">
              <small
                >{{ a.position }} ·
                {{ a.locked ? "Зафиксировано" : a.value ? "Черновик" : "Нет ответа" }} ·
                {{ a.score === null ? "Ожидает проверки" : format(a.score) + " из 1" }}</small
              >
              <strong class="question-text">{{ a.text }}</strong>
              <p class="answer-copy">{{ a.value || "Без ответа" }}</p>
              <small v-if="a.reference"
                >{{ a.type === "text" ? "Эталон" : "Верный ответ" }} · {{ a.reference }}</small
              >
              <form
                v-if="a.type === 'text' && a.locked && a.value && !published"
                class="grade-line"
                @submit.prevent="submit(a)"
              >
                <label
                  >Балл от 0 до 1<input
                    inputmode="decimal"
                    :value="scores[a.id] ?? a.manual ?? ''"
                    @input="scores[a.id] = ($event.target as HTMLInputElement).value"
                    required
                    placeholder="0,5"
                /></label>
                <Button size="sm" :disabled="busy || !online"><Check />Сохранить</Button>
              </form>
            </article>
          </template>
          <p v-else class="editor-hint">Выберите студента, чтобы увидеть его ответы.</p>
        </div>
      </div>
    </template>
  </dialog>
</template>
