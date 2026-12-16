<script setup lang="ts">
import TestPanel from "@/components/TestPanel.vue";
import QueuePanel from "@/components/QueuePanel.vue";
import { CircleCheck } from "@lucide/vue";
import { Button } from "@/components/ui/button";
import { useAttendance, type LiveConfig } from "@/lib/useAttendance";
const props = defineProps<{ config: LiveConfig; ended?: boolean }>();
const {
  state,
  testError,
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
</script>
<template>
  <section class="paper stack checkin" aria-label="Посещаемость">
    <div class="check-head">
      <h2>Посещаемость</h2>
      <small role="status" :class="{ connected: online }">{{ connection }}</small>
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
    <p v-if="problem" role="alert">{{ problem }}</p>
  </section>
  <TestPanel
    v-if="state?.tests"
    :tests="state.tests"
    :online="online"
    :error="testError"
    :send="sendTest"
    :refresh="refresh"
  />
  <QueuePanel
    v-if="state?.queue"
    :q="state.queue"
    :busy="queueBusy || !online"
    :error="queueError"
    :send="sendQueue"
  />
</template>
