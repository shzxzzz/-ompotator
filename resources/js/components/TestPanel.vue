<script setup lang="ts">
import { computed, ref, watch } from "vue";
import { Link } from "@inertiajs/vue3";
import { ClipboardList, Play, Square, X } from "@lucide/vue";
import { Button } from "@/components/ui/button";
import AttemptForm from "@/components/AttemptForm.vue";
import type { RoomTests, TestSender } from "@/lib/useAttendance";
const props = defineProps<{
  tests: RoomTests;
  online: boolean;
  error: string;
  send: TestSender;
  refresh: () => Promise<void>;
}>();
const run = computed(() => props.tests.active);
const teacher = computed(() => !!props.tests.templates);
const dialog = ref<HTMLDialogElement>(),
  selected = ref(0),
  working = ref(false);
watch(
  () => run.value?.id,
  () => dialog.value?.close(),
);
function launch() {
  selected.value = props.tests.templates?.[0]?.id ?? 0;
  dialog.value?.showModal();
}
async function submit() {
  if (working.value || !props.online) return;
  working.value = true;
  try {
    const result = await props.send(
      teacher.value
        ? run.value
          ? { action: "close", run: run.value.id, confirmed: true }
          : {
              action: "launch",
              template: selected.value,
              previous: props.tests.history[0]?.id ?? 0,
            }
        : { action: "start", run: run.value?.id },
    );
    if (result === "ok") dialog.value?.close();
  } finally {
    working.value = false;
  }
}
</script>
<template>
  <section
    class="run-panel"
    :class="teacher ? 'run-host' : 'paper stack'"
    aria-label="Тестирование"
  >
    <div v-if="teacher" class="run-bar">
      <div class="run-title">
        <ClipboardList :size="21" />
        <div>
          <h2>{{ run?.title ?? "Тестирование" }}</h2>
          <small v-if="run"
            >Приём открыт · Начали {{ run.started }} · Завершили {{ run.finished }}</small
          >
          <small v-else>{{
            tests.templates?.length
              ? "Выберите самостоятельный тест для занятия"
              : "Самостоятельных тестов пока нет"
          }}</small>
        </div>
      </div>
      <Button v-if="run" variant="outline" :disabled="!online" @click="dialog?.showModal()"
        ><Square />Завершить приём ответов</Button
      >
      <Button v-else-if="tests.templates?.length" :disabled="!online" @click="launch"
        ><Play />Запустить тест</Button
      >
      <Button v-else as-child><Link href="/tests/new">Создать тест</Link></Button>
    </div>
    <template v-else-if="run">
      <div class="run-title">
        <ClipboardList :size="21" />
        <h2>{{ run.title }}</h2>
      </div>
      <template v-if="run.phase === 'ready'">
        <p>
          Вопросов · {{ run.total }}<br />{{
            run.minutes ? "На попытку даётся " + run.minutes + " мин." : "Без ограничения времени."
          }}
        </p>
        <p>
          {{
            run.noReturn
              ? "Вернуться к предыдущему вопросу нельзя."
              : "До отправки можно менять ответы."
          }}
          Доступна одна попытка.
        </p>
        <Button :disabled="!online || working" @click="submit">Начать тест</Button>
      </template>
      <AttemptForm
        v-else-if="run.task"
        :key="run.id + '-' + run.task.version"
        :task="run.task"
        :run-id="run.id"
        :total="run.total"
        :no-return="run.noReturn"
        :server-now="tests.now"
        :online="online"
        :send="send"
        :refresh="refresh"
      />
      <p v-else role="status">
        {{
          run.phase === "timeout"
            ? "Время истекло. Сохранены последние подтверждённые ответы."
            : "Тест завершён. Ответы отправлены."
        }}
      </p>
    </template>
    <p v-else-if="!tests.history.length">Тест ещё не начат</p>
    <p v-if="error && !dialog?.open" role="alert">{{ error }}</p>
    <details v-if="tests.history.length" class="run-history">
      <summary>Приём завершён · {{ tests.history.length }}</summary>
      <p v-for="h in tests.history" :key="h.id">
        {{ h.title }} · № {{ h.id }}
        <span v-if="!teacher">
          ·
          {{
            h.phase === "missed"
              ? "Вы не начинали тест"
              : h.phase === "timeout"
                ? "Время истекло"
                : h.phase === "submitted"
                  ? "Ответы отправлены"
                  : "Ответы зафиксированы преподавателем"
          }}</span
        >
      </p>
    </details>
    <dialog v-if="teacher" ref="dialog" class="sheet" aria-label="Управление тестом">
      <div class="spread">
        <h2>{{ run ? "Завершить приём?" : "Запуск теста" }}</h2>
        <Button variant="ghost" size="icon" aria-label="Закрыть" @click="dialog?.close()"
          ><X
        /></Button>
      </div>
      <form class="stack" @submit.prevent="submit">
        <p v-if="run">
          Все попытки по тесту «{{ run.title }}» завершатся. Сохранятся только ответы, которые успел
          получить сервер. Результаты останутся скрытыми.
        </p>
        <template v-else>
          <label
            >Самостоятельный тест<select v-model="selected">
              <option v-for="item in tests.templates" :value="item.id" :key="item.id">
                {{ item.title }}
              </option>
            </select></label
          >
          <p class="editor-hint">
            У каждого студента будет одна попытка. Таймер начнётся, когда студент откроет тест.
          </p>
        </template>
        <p v-if="error" role="alert">{{ error }}</p>
        <Button type="submit" :disabled="!online || working">{{
          run ? "Завершить приём" : "Открыть тест студентам"
        }}</Button>
      </form>
    </dialog>
  </section>
</template>
