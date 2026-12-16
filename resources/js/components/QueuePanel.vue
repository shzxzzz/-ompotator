<script setup lang="ts">
import DetailSheet from "@/components/DetailSheet.vue";
import { computed, ref, watch } from "vue";
import {
  ListOrdered,
  ChevronUp,
  ChevronDown,
  GripVertical,
  Pencil,
  Trash2,
  BellRing,
  Settings2,
} from "@lucide/vue";
import { Button } from "@/components/ui/button";
import type { Reason, RoomQueue } from "@/lib/useAttendance";

const props = defineProps<{
  q: RoomQueue;
  busy: boolean;
  error: string;
  send: (data: Record<string, unknown>) => Promise<boolean>;
}>();
const selected = ref<Reason>(),
  editing = ref<Reason>(),
  label = ref(""),
  field = ref<HTMLInputElement>();
const drag = ref<{ id: number; version?: number }>(),
  over = ref<number>();
const list = computed(() => props.q.waiting ?? []);
watch(
  () => props.q.reasons,
  (reasons) => {
    if (!reasons.some((r) => r.id === selected.value?.id && r.revision === selected.value.revision))
      selected.value = undefined;
  },
);
function edit(reason?: Reason) {
  editing.value = reason;
  label.value = reason?.label ?? "";
  if (reason) field.value?.focus();
}
async function submit() {
  const data = editing.value
    ? { action: "edit", id: editing.value.id, revision: editing.value.revision }
    : { action: "add" };
  if (await props.send({ ...data, label: label.value.trim() })) edit();
}
async function remove(reason: Reason) {
  if (
    (await props.send({ action: "delete", id: reason.id, revision: reason.revision })) &&
    editing.value?.id === reason.id
  )
    edit();
}
function move(id: number, to: number, version = props.q.version) {
  const order = list.value.map((p) => p.id);
  const from = order.indexOf(id);
  if (props.busy || from < 0 || from === to || to < 0 || to >= order.length) return;
  order.splice(from, 1);
  order.splice(to, 0, id);
  void props.send({ action: "order", order, version });
}
function start(event: DragEvent, id: number) {
  drag.value = { id, version: props.q.version };
  event.dataTransfer?.setData("text/plain", String(id));
}
function end() {
  drag.value = undefined;
  over.value = undefined;
}
function drop(i: number) {
  if (drag.value) move(drag.value.id, i, drag.value.version);
  end();
}
</script>

<template>
  <section class="queue-panel paper stack" aria-label="Очередь">
    <div class="check-head">
      <h2><ListOrdered :size="21" />Очередь</h2>
      <button
        v-if="q.waiting"
        class="queue-toggle"
        :disabled="busy"
        @click="send({ action: 'toggle', open: !q.open, epoch: q.epoch })"
      >
        {{ q.open ? "Закрыть запись" : "Открыть запись" }}
      </button>
    </div>
    <p v-if="error" role="alert">{{ error }}</p>
    <template v-if="q.waiting">
      <div v-if="q.called" class="queue-call stack" aria-live="polite">
        <small>Сейчас у вас</small>
        <strong>{{ q.called.name }}</strong>
        <p>{{ q.called.group }} · {{ q.called.reason }}</p>
        <div class="flex flex-wrap gap-1">
          <Button size="sm" :disabled="busy" @click="send({ action: 'finish', id: q.called.id })"
            >Завершить</Button
          >
          <Button
            size="sm"
            variant="ghost"
            :disabled="busy"
            @click="send({ action: 'skip', id: q.called.id })"
            >Пропустить</Button
          >
        </div>
      </div>
      <div class="queue-list">
        <small v-if="list.length" aria-live="polite">Ожидают · {{ list.length }}</small>
        <p v-else class="queue-empty">
          {{
            q.open
              ? q.reasons.length
                ? "Пока никто не записался"
                : "Добавьте причину, чтобы студенты могли записаться."
              : "Запись закрыта"
          }}
        </p>
        <div
          class="queue-row"
          v-for="(p, i) in list"
          :key="p.id"
          :draggable="!busy"
          @dragstart="start($event, p.id)"
          @dragover.prevent="over = p.id"
          @drop.prevent="drop(i)"
          @dragend="end"
          :class="{ target: drag && over === p.id }"
        >
          <div class="queue-index">{{ i + 1 }}<GripVertical :size="16" /></div>
          <div class="journal-name">{{ p.name }}<small>{{ p.group }} · {{ p.reason }}</small></div>
          <div class="queue-arrows">
            <button
              :disabled="busy || i === 0"
              :aria-label="'Выше, ' + p.name"
              @click="move(p.id, i - 1)"
            >
              <ChevronUp />
            </button>
            <button
              :disabled="busy || i === list.length - 1"
              :aria-label="'Ниже, ' + p.name"
              @click="move(p.id, i + 1)"
            >
              <ChevronDown />
            </button>
          </div>
        </div>
      </div>
      <Button
        :disabled="busy || !!q.called || !list.length"
        @click="send({ action: 'call', version: q.version })"
        >Вызвать следующего</Button
      >
      <small v-if="q.called">Сначала завершите или пропустите текущее обращение.</small>
      <DetailSheet title="Причины обращения">
        <template #trigger="{ open }"
          ><button type="button" class="reason-trigger" aria-haspopup="dialog" @click="open">
            <Settings2 :size="17" />Причины обращения
          </button></template
        >
        <p v-if="error" role="alert">{{ error }}</p>
        <small>Для всех ваших занятий. В очереди останутся исходные названия.</small>
        <div class="queue-row" v-for="reason in q.reasons" :key="reason.id">
          <span class="flex-1">{{ reason.label }}</span>
          <button :disabled="busy" :aria-label="'Изменить, ' + reason.label" @click="edit(reason)">
            <Pencil />
          </button>
          <button :disabled="busy" :aria-label="'Удалить, ' + reason.label" @click="remove(reason)">
            <Trash2 />
          </button>
        </div>
        <form class="stack mt-3" @submit.prevent="submit">
          <label
            >{{ editing ? "Изменить причину" : "Новая причина"
            }}<input ref="field" v-model="label" maxlength="80" required :disabled="busy"
          /></label>
          <div class="flex gap-2">
            <Button type="submit" variant="outline" :disabled="busy || !label.trim()">{{
              editing ? "Сохранить" : "Добавить"
            }}</Button>
            <Button v-if="editing" type="button" variant="ghost" @click="edit()">Отмена</Button>
          </div>
        </form>
      </DetailSheet>
    </template>
    <template v-else>
      <div v-if="q.mine" class="stack">
        <div v-if="q.mine.state === 'called'" role="alert" class="queue-call">
          <BellRing /><strong>Вас вызывают</strong>
          <p>Подойдите к преподавателю</p>
        </div>
        <div v-else role="status" class="queue-place">
          <strong>{{ q.mine.position }}</strong>Ваше место
        </div>
        <p>{{ q.mine.reason }}</p>
        <Button variant="outline" :disabled="busy" @click="send({ action: 'leave', id: q.mine.id })"
          >Выйти из очереди</Button
        >
      </div>
      <template v-else>
        <p v-if="q.notice" role="status">
          {{
            q.notice === "finished"
              ? "Обращение завершено"
              : "Вас пропустили. Можно записаться снова, когда запись открыта."
          }}
        </p>
        <p v-if="!q.open">Запись закрыта</p>
        <p v-else-if="!q.reasons.length">Преподаватель ещё не добавил причины обращения.</p>
        <template v-else>
          <label
            >Причина обращения
            <select v-model="selected" :disabled="busy">
              <option :value="undefined" disabled>Выберите причину</option>
              <option v-for="r in q.reasons" :key="r.id" :value="r">{{ r.label }}</option>
            </select>
          </label>
          <Button
            :disabled="busy || !selected"
            @click="
              send({
                action: 'join',
                reason: selected?.id,
                reasonRevision: selected?.revision,
                epoch: q.epoch,
                revision: q.revision,
              })
            "
            >Встать в очередь</Button
          >
        </template>
      </template>
    </template>
  </section>
</template>
