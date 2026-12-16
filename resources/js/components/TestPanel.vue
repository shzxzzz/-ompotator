<script setup lang="ts">
import DetailSheet from "@/components/DetailSheet.vue";
import { computed, ref, watch } from "vue";
import { Link } from "@inertiajs/vue3";
import { ClipboardList, Play, Square, X } from "@lucide/vue";
import { Button } from "@/components/ui/button";
import QuickEditor from "@/components/QuickEditor.vue";
import TestReview from "@/components/TestReview.vue";
import AttemptForm from "@/components/AttemptForm.vue";
import type { RoomTests, TestSender } from "@/lib/useAttendance";
const props = defineProps<{
  quick?: boolean;
  tests: RoomTests;
  online: boolean;
  error: string;
  send: TestSender;
  refresh: () => Promise<void>;
}>();
const run = computed(() => props.tests.active);
const unpublished = computed(() => props.tests.history.filter((h) => !h.result));
const reviewing = ref<number>();
async function control(action: "next" | "pause") {
  if (!run.value || working.value) return;
  working.value = true;
  try {
    await props.send({
      action,
      run: run.value.id,
      step: run.value.step,
      accepting: run.value.accepting,
    });
  } finally {
    working.value = false;
  }
}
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
              mode: props.tests.templates?.find((t) => t.id === selected.value)?.mode,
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
    :aria-label="quick ? 'Быстрые вопросы' : 'Тестирование'"
  >
    <template v-if="teacher && tests.closed"
      ><h2>{{ quick ? "Быстрые вопросы" : "Тесты" }}</h2>
      <p v-if="!tests.history.length" class="editor-hint">
        {{ quick ? "Вопросов не было" : "Тесты не проводились" }}
      </p></template
    >
    <QuickEditor
      v-if="teacher && quick && !tests.closed && !run"
      :previous="tests.history[0]?.id ?? 0"
      :online="online"
      :send="send"
      :error="error"
    />
    <div v-else-if="teacher && !tests.closed" class="run-bar">
      <div class="run-title">
        <ClipboardList :size="21" />
        <div>
          <h2>{{ quick ? "Быстрый вопрос · " : "" }}{{ run?.title ?? "Тестирование" }}</h2>
          <small v-if="run"
            >Приём открыт · Начали {{ run.started
            }}<span v-if="!quick"> · Завершили {{ run.finished }}</span></small
          >
          <small v-else>{{
            tests.templates?.length ? "Выберите тест для занятия" : "Шаблонов пока нет"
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
    <div v-if="teacher && run" class="run-controls">
      <Button variant="outline" @click="reviewing = run.id">Ответы студентов</Button>
      <template v-if="run.guided">
        <Button
          v-if="run.accepting"
          variant="outline"
          :disabled="working || !online"
          @click="control('pause')"
          >Закрыть вопрос</Button
        >
        <Button
          v-if="(run.step ?? 0) < run.total"
          :disabled="working || !online"
          @click="control('next')"
          >{{ run.step ? "Следующий вопрос" : "Открыть первый вопрос" }}</Button
        >
        <div class="guided-prompt">
          <small>{{
            run.step
              ? "Вопрос " +
                run.step +
                " из " +
                run.total +
                (run.accepting ? " · Открыт" : " · Закрыт")
              : "Первый вопрос · Только преподавателю"
          }}</small>
          <strong class="question-text">{{ run.prompts?.[(run.step || 1) - 1] }}</strong>
        </div>
      </template>
    </div>
    <template v-else-if="!teacher && run">
      <div class="run-title">
        <ClipboardList :size="21" />
        <h2>{{ quick ? "Быстрый вопрос" : run.title }}</h2>
      </div>
      <template v-if="quick && run.phase === 'ready'"
        ><p>{{ run.title }}</p>
        <Button :disabled="!online || working" @click="submit">Ответить</Button></template
      >
      <template v-else-if="run.phase === 'ready'">
        <p>
          Вопросов · {{ run.total }}<br />{{
            run.minutes ? "На попытку даётся " + run.minutes + " мин." : "Без ограничения времени."
          }}
        </p>
        <p v-if="run.guided">
          Преподаватель открывает вопросы для всей группы. После перехода ответы фиксируются.
        </p>
        <p v-else>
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
        :guided="run.guided"
        :quick="quick"
        :run-id="run.id"
        :total="run.total"
        :no-return="run.noReturn"
        :server-now="tests.now"
        :online="online"
        :send="send"
        :refresh="refresh"
      />
      <p v-else-if="run.guided && run.phase === 'running'" role="status">
        {{
          !run.step
            ? "Ждём первый вопрос"
            : run.step === run.total
              ? "Последний вопрос закрыт. Ответы зафиксированы."
              : "Вопрос закрыт. Ждём следующий."
        }}
      </p>
      <p v-else role="status">
        {{
          run.phase === "timeout"
            ? "Время истекло. Сохранены последние подтверждённые ответы."
            : "Тест завершён. Ответы отправлены."
        }}
      </p>
    </template>
    <div v-else-if="!teacher && !tests.history.length" class="test-wait">
      <ClipboardList :size="30" />
      <h2>Тест ещё не начат</h2>
      <p>Когда преподаватель запустит тест, он появится здесь.</p>
    </div>
    <h2 v-if="quick && !teacher && tests.history.length">Быстрые вопросы</h2>
    <p v-if="error && !dialog?.open" role="alert">{{ error }}</p>
    <TestReview
      v-if="teacher && reviewing"
      :key="reviewing"
      :id="reviewing"
      :now="tests.now"
      :online="online"
      :error="error"
      :send="send"
      @close="reviewing = undefined"
    />
    <section
      v-for="h in tests.history.filter((item) => item.result)"
      :key="h.id"
      class="result-block stack"
    >
      <template v-if="h.result">
        <small>Результаты опубликованы · № {{ h.id }}</small>
        <h2>{{ h.title }}</h2>
        <strong>{{ h.result.percent.replace(".", ",") }}%</strong>
        <p>
          Баллы · {{ h.result.points.replace(".", ",") }} из {{ h.total }}<br />Выполнено ·
          {{ h.result.progress.replace(".", ",") }}%
        </p>
        <DetailSheet
          title="Мои ответы"
          :subtitle="h.title + ' · ' + h.result.percent.replace('.', ',') + '%'"
          v-slot="{ active }"
        >
          <div class="my-answers" v-if="active">
            <article v-for="a in h.result.answers" :key="a.position">
              <small>{{ a.position }} · {{ a.score.replace(".", ",") }} из 1</small>
              <p class="question-text">{{ a.text }}</p>
              <p class="answer-copy">{{ a.value || "Без ответа" }}</p>
            </article>
          </div></DetailSheet
        >
      </template>
    </section>
    <section v-if="teacher && tests.history.length" class="run-history">
      <h3>Приём завершён · {{ tests.history.length }}</h3>
      <p v-for="h in tests.history" :key="h.id" class="spread">
        <span
          >{{ h.title }} · № {{ h.id
          }}<small v-if="!quick" class="block"
            >{{ h.guided ? "С преподавателем" : "Самостоятельный" }} · Вопросов {{ h.total }} ·
            {{ h.minutes ? h.minutes + " мин" : "Без таймера"
            }}{{ h.noReturn ? " · Без возврата" : "" }}</small
          ></span
        >
        <Button variant="outline" @click="reviewing = h.id">{{
          h.published ? "Результаты" : "Проверить ответы"
        }}</Button>
      </p>
    </section>
    <DetailSheet v-else-if="unpublished.length" :title="'Приём завершён · ' + unpublished.length">
      <p v-for="h in unpublished" :key="h.id" class="stack history-entry">
        <strong>{{ h.title }} · № {{ h.id }}</strong>
        <span>
          {{
            h.phase === "missed"
              ? quick
                ? "Вы не открывали вопрос"
                : "Вы не начинали тест"
              : h.phase === "timeout"
                ? "Время истекло"
                : h.phase === "submitted"
                  ? "Ответы отправлены"
                  : "Ответы зафиксированы преподавателем"
          }}</span
        >
      </p>
    </DetailSheet>
    <dialog v-if="teacher" ref="dialog" class="sheet" aria-label="Управление тестом">
      <div class="spread">
        <h2>{{ run ? "Завершить приём?" : "Запуск теста" }}</h2>
        <Button variant="ghost" size="icon" aria-label="Закрыть" @click="dialog?.close()"
          ><X
        /></Button>
      </div>
      <form class="stack" @submit.prevent="submit">
        <p v-if="quick && run">
          Приём ответов на быстрый вопрос завершится. Результаты останутся скрытыми до публикации.
        </p>
        <p v-else-if="run">
          Все попытки по тесту «{{ run.title }}» завершатся. Сохранятся только ответы, которые успел
          получить сервер. Результаты останутся скрытыми.
        </p>
        <template v-else>
          <label
            >Шаблон теста<select v-model="selected">
              <option v-for="item in tests.templates" :value="item.id" :key="item.id">
                {{ item.title }} ·
                {{ item.mode === "teacher_led" ? "С преподавателем" : "Самостоятельный" }}
              </option>
            </select></label
          >
          <p class="editor-hint">
            {{
              tests.templates?.find((t) => t.id === selected)?.mode === "teacher_led"
                ? "Вы будете открывать вопросы по одному для всех студентов."
                : "У каждого студента одна попытка. Если задан таймер, он начнётся при старте попытки."
            }}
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
