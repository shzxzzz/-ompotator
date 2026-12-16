<script setup lang="ts">
import DetailSheet from "@/components/DetailSheet.vue";
import TestPanel from "@/components/TestPanel.vue";
import QueuePanel from "@/components/QueuePanel.vue";
import { ref, watch, computed, nextTick } from "vue";
import { CircleCheck, MessageCircleQuestion, ArrowRight } from "@lucide/vue";
import { Button } from "@/components/ui/button";
import { useAttendance, type LiveConfig } from "@/lib/useAttendance";
const props = defineProps<{ config: LiveConfig; ended?: boolean }>();
const {
  state,
  testError,
  sendQuick,
  quickError,
  sendTest,
  refresh,
  queueBusy,
  queueError,
  sendQueue,
  connection,
  online,
  saving,
  problem,
  save,
} = useAttendance(props.config, props.ended);
const tab = ref("tests"),
  starting = ref(false);

const quickSheet = ref<InstanceType<typeof DetailSheet>>();
const question = computed(() => state.value?.quick.active);
watch(
  () => question.value?.id,
  () => quickSheet.value?.close(),
);
async function toggleQuestion() {
  if (starting.value || !question.value) return;

  if (question.value.phase === "ready") {
    starting.value = true;
    const id = question.value.id;
    const result = await sendQuick({ action: "start", run: id });
    starting.value = false;
    if (result !== "ok" || question.value?.id !== id) return;
  }
  await nextTick();
  quickSheet.value?.open();
}
</script>
<template>
  <div class="student-status">
    <small role="status" :class="{ connected: online }">{{ connection }}</small>
    <span v-if="state?.closed">Занятие завершено</span>
    <button v-else-if="state?.queue?.mine?.state === 'called'" role="alert" @click="tab = 'queue'">
      Вас вызывают · Очередь
    </button>
    <span class="mobile-presence" v-else-if="state?.mine?.present"
      >Вы на паре · {{ state.mine.time }}</span
    >
    <span class="mobile-presence" v-else-if="state?.open">Отметка открыта</span>
  </div>
  <p v-if="problem" role="alert">{{ problem }}</p>
  <div v-if="question" aria-live="polite" class="question-alert">
    <button
      class="quick-notice"
      :disabled="starting || (!online && question.phase === 'ready')"
      aria-haspopup="dialog"
      @click="toggleQuestion"
    >
      <MessageCircleQuestion /><span>{{
        question.task?.revision ? "Быстрый вопрос" : "Новый быстрый вопрос"
      }}</span>
      <strong>Открыть</strong><ArrowRight />
    </button>
    <p v-if="quickError" role="alert">{{ quickError }}</p>
  </div>
  <DetailSheet ref="quickSheet" v-if="state && question" title="Быстрый вопрос"
    ><template #trigger></template
    ><TestPanel
      quick
      :tests="{ ...state.quick, history: [] }"
      :online="online"
      :error="quickError"
      :send="sendQuick"
      :refresh="refresh"
    />
  </DetailSheet>
  <nav v-if="!ended" class="student-tabs" aria-label="Раздел занятия">
    <button
      v-for="(label, key) in { tests: 'Тестирование', mark: 'Отметка', queue: 'Очередь' }"
      :key="key"
      :aria-pressed="tab === key"
      @click="tab = key"
    >
      {{ label }}
    </button>
  </nav>
  <div class="student-grid" :data-tab="tab" :class="{ ended }">
    <div class="student-tests stack">
      <TestPanel
        v-if="state?.tests"
        :tests="state.tests"
        :online="online"
        :error="testError"
        :send="sendTest"
        :refresh="refresh"
      />
      <TestPanel
        v-if="state?.quick.history.length"
        quick
        :tests="{ ...state.quick, active: null }"
        :online="online"
        error=""
        :send="sendQuick"
        :refresh="refresh"
      />
    </div>
    <div class="student-side stack" v-if="!ended">
      <section class="paper stack checkin" aria-label="Посещаемость">
        <div class="check-head">
          <h2>Посещаемость</h2>
        </div>
        <p v-if="state?.closed">Занятие завершено</p>
        <p v-else-if="state?.mine?.present" class="confirmed" role="status">
          <CircleCheck />Вы на паре · {{ state.mine.time }}
        </p>
        <Button
          v-else-if="state?.open && state.mine"
          :disabled="saving || !online"
          @click="save({ epoch: state.epoch, revision: state.mine.revision })"
          >{{ saving ? "Сохраняем…" : "Я на паре" }}</Button
        >
        <p v-else-if="state">Отметка закрыта</p>
      </section>
      <QueuePanel
        v-if="state?.queue"
        :q="state.queue"
        :busy="queueBusy || !online"
        :error="queueError"
        :send="sendQueue"
      />
    </div>
  </div>
</template>
