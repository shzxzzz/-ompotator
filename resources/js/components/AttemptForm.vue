<script setup lang="ts">
import { computed, ref, watch, onUnmounted } from "vue";
import { ArrowLeft, ArrowRight, Clock3 } from "@lucide/vue";
import { Button } from "@/components/ui/button";
import type { Task, TestSender, Answer } from "@/lib/useAttendance";
import { types } from "@/lib/bank";
const props = defineProps<{
  task: Task;
  runId: number;
  total: number;
  guided?: boolean;
  quick?: boolean;
  noReturn: boolean;
  serverNow: number;
  online: boolean;
  send: TestSender;
  refresh: () => Promise<void>;
}>();
const draft = ref<Answer>(props.task.answer);
const serverAnswer = computed(() => {
  const value = props.task.answer;
  if (value === null) return "без ответа";
  const options = props.task.options;
  if (!options) return String(value);
  return (Array.isArray(value) ? value : [Number(value)]).map((i) => options[i]).join(", ");
});
const dirty = ref(false),
  saving = ref(false),
  moving = ref(false),
  conflict = ref(false);
const confirm = ref<HTMLDialogElement>();
let revision = props.task.revision;
let disposed = false,
  debounce = 0,
  clock = 0;
let end = Infinity;
const seconds = ref(0);
function tick() {
  if (!props.task.deadline) return;
  seconds.value = Math.max(0, Math.ceil((end - performance.now()) / 1000));
  if (seconds.value === 0 && props.online && !disposed) void props.refresh();
}
watch(
  () => props.serverNow,
  (now) => {
    if (!props.task.deadline) return;
    end = Math.min(end, performance.now() + props.task.deadline - now);
    seconds.value = Math.max(0, Math.ceil((end - performance.now()) / 1000));
  },
  { immediate: true },
);
if (props.task.deadline) clock = window.setInterval(tick, 1000);
const expired = computed(() => !!props.task.deadline && !seconds.value);
const time = computed(
  () => Math.floor(seconds.value / 60) + ":" + String(seconds.value % 60).padStart(2, "0"),
);
onUnmounted(() => {
  disposed = true;
  clearTimeout(debounce);
  clearInterval(clock);
});
const same = (a: Answer, b: Answer) => JSON.stringify(a) === JSON.stringify(b);
function restore() {
  draft.value = props.task.answer;
  revision = props.task.revision;
  dirty.value = false;
  conflict.value = false;
}
watch(
  () => props.task.revision,
  () => {
    if (saving.value) return;
    reconcile();
  },
);
function reconcile() {
  if (!dirty.value || same(draft.value, props.task.answer)) restore();
  else conflict.value = true;
}
function keepLocal() {
  if (!props.online || expired.value || saving.value) return;
  revision = props.task.revision;
  conflict.value = false;
  void flush();
}
function change(value: Answer) {
  draft.value = value;
  dirty.value = true;
  clearTimeout(debounce);
  debounce = window.setTimeout(flush, 350);
}
function pick(index: number) {
  if (props.task.type !== "multiple") {
    change(index);
    return;
  }
  const selected = Array.isArray(draft.value) ? draft.value : [];
  change(selected.includes(index) ? selected.filter((i) => i !== index) : [...selected, index]);
}
function base() {
  return { run: props.runId, position: props.task.position, version: props.task.version, revision };
}
async function flush(): Promise<boolean> {
  if (disposed || saving.value || !props.online || conflict.value || expired.value) return false;
  clearTimeout(debounce);
  if (!dirty.value) return true;
  const answer = draft.value;
  saving.value = true;
  const status = await props.send({
    ...base(),
    action: "answer",
    answer,
    mutation: crypto.randomUUID(),
  });
  saving.value = false;
  if (disposed) return false;
  if (status === "conflict" || (status !== "ok" && props.task.revision !== revision)) {
    reconcile();
    return false;
  }
  if (status !== "ok") {
    if (status === "invalid" && !same(answer, draft.value)) return flush();
    return false;
  }
  if (props.task.revision !== revision + 1) {
    reconcile();
    return false;
  }
  revision = props.task.revision;
  if (!same(answer, draft.value)) return flush();
  restore();
  return true;
}
watch(
  () => props.online,
  (online) => {
    if (online && dirty.value && !conflict.value) void flush();
  },
);
async function advance(to?: number) {
  if (moving.value || saving.value) return;
  moving.value = true;
  try {
    if (!(await flush())) {
      confirm.value?.close();
      return;
    }
    if (to === undefined) {
      confirm.value?.showModal();
      return;
    }
    await props.send({ ...base(), action: "move", to });
  } finally {
    moving.value = false;
  }
}
async function finish() {
  if (!props.online || moving.value || dirty.value) return;
  moving.value = true;
  confirm.value?.close();
  await props.send({ ...base(), action: "finish", confirmed: true });
  moving.value = false;
}
</script>
<template>
  <div class="attempt stack">
    <div v-if="!quick" class="check-head">
      <small>Вопрос {{ task.position }} из {{ total }}</small>
      <strong v-if="task.deadline" class="run-time" :class="{ urgent: seconds <= 60 }"
        ><Clock3 :size="16" />{{ time }}</strong
      >
    </div>
    <progress
      v-if="!quick"
      :value="task.answered"
      :max="total"
      :aria-label="'Отвечено ' + task.answered + ' из ' + total"
    ></progress>
    <strong class="question-text">{{ task.text }}</strong>
    <p class="editor-hint">{{ types[task.type] }}</p>
    <div v-if="task.options" class="run-options">
      <label v-for="(answer, i) in task.options" :key="i" class="choice">
        <input
          :type="task.type === 'multiple' ? 'checkbox' : 'radio'"
          :name="'response-' + runId"
          :checked="Array.isArray(draft) ? draft.includes(i) : draft === i"
          :disabled="moving || expired"
          @change="pick(i)"
        /><span>{{ answer }}</span>
      </label>
    </div>
    <textarea
      v-else-if="task.type === 'text'"
      aria-label="Ваш ответ"
      :value="String(draft ?? '')"
      rows="4"
      maxlength="10000"
      :disabled="moving || expired"
      placeholder="Ваш ответ"
      @input="change(($event.target as HTMLTextAreaElement).value)"
    ></textarea>
    <input
      v-else
      inputmode="decimal"
      aria-label="Численный ответ"
      :value="String(draft ?? '')"
      maxlength="200"
      :disabled="moving || expired"
      placeholder="Введите число"
      @input="change(($event.target as HTMLInputElement).value)"
    />
    <div class="run-save">
      <small role="status">{{
        expired
          ? "Время истекло"
          : conflict
            ? "Ответ изменён в другой вкладке"
            : dirty && !online
              ? "Нет связи. Ответ не сохранён"
              : saving
                ? "Сохраняем…"
                : dirty
                  ? "Ответ не сохранён"
                  : task.revision
                    ? "Ответ сохранён"
                    : "Пока без ответа"
      }}</small>
      <template v-if="conflict"
        ><button type="button" @click="restore">Принять сохранённый</button>
        <button type="button" :disabled="saving || !online || expired" @click="keepLocal">
          Сохранить мой
        </button></template
      >
      <button v-else-if="draft !== null && !expired" :disabled="moving" @click="change(null)">
        Очистить
      </button>
    </div>
    <p v-if="conflict" class="answer-copy" role="alert">
      Ваш ввод пока сохранён только в этой вкладке. На сервере — {{ serverAnswer }}.
    </p>
    <p v-if="quick" class="editor-hint">
      Ответ можно менять до закрытия вопроса. Балл не входит в тест.
    </p>
    <p v-else-if="guided" class="editor-hint">Следующий вопрос откроет преподаватель.</p>
    <template v-else>
      <div class="run-nav">
        <Button
          v-if="!noReturn && task.position > 1"
          variant="outline"
          :disabled="moving || saving || expired || !online"
          @click="advance(task.position - 1)"
          ><ArrowLeft />Назад</Button
        >
        <Button
          v-if="task.position < total"
          :disabled="moving || saving || expired || !online"
          @click="advance(task.position + 1)"
          >Далее<ArrowRight
        /></Button>
      </div>
      <small v-if="noReturn && task.position < total" class="editor-hint"
        >После перехода вернуться к вопросу нельзя.</small
      >
      <Button
        :variant="task.position === total ? 'default' : 'outline'"
        :disabled="moving || saving || expired || !online"
        @click="advance()"
        >Завершить тест</Button
      >
      <dialog class="sheet" ref="confirm" aria-label="Завершение теста">
        <div class="stack">
          <h2>Завершить тест?</h2>
          <p>Отвечено {{ task.answered }} из {{ total }}. После отправки изменить ответы нельзя.</p>
          <Button :disabled="!online || expired || moving" @click="finish">Отправить ответы</Button>
          <Button variant="outline" @click="confirm?.close()">Продолжить тест</Button>
        </div>
      </dialog></template
    >
  </div>
</template>
