<script setup lang="ts">
import { ref, computed, watch } from "vue";
import { MessageCircleQuestion, X, Plus } from "@lucide/vue";
import { Button } from "@/components/ui/button";
import { types } from "@/lib/bank";
import type { TestSender } from "@/lib/useAttendance";
const props = defineProps<{ previous: number; send: TestSender; online: boolean; error: string }>();
const dialog = ref<HTMLDialogElement>(),
  preview = ref(false),
  busy = ref(false);
const type = ref<keyof typeof types>("single"),
  text = ref(""),
  value = ref(""),
  explanation = ref("");
const options = ref(["", ""]),
  correct = ref<number[]>([]);
const choices = computed(() => (type.value === "boolean" ? ["Верно", "Неверно"] : options.value));
const selectable = computed(() => ["single", "multiple", "boolean"].includes(type.value));
watch(type, () => (correct.value = []));
function toggle(i: number) {
  correct.value =
    type.value !== "multiple"
      ? [i]
      : correct.value.includes(i)
        ? correct.value.filter((n) => n !== i)
        : [...correct.value, i];
}
function remove(i: number) {
  options.value.splice(i, 1);
  correct.value = correct.value.filter((n) => n !== i).map((n) => (n > i ? n - 1 : n));
}
async function publish() {
  if (!preview.value || busy.value || !props.online) return;
  busy.value = true;
  try {
    const result = await props.send({
      action: "launch",
      previous: props.previous,
      type: type.value,
      text: text.value,
      options: choices.value,
      correct: correct.value,
      value: value.value,
      explanation: explanation.value,
    });
    if (result === "ok") dialog.value?.close();
    else preview.value = false;
  } finally {
    busy.value = false;
  }
}
</script>
<template>
  <div class="run-bar">
    <div class="run-title">
      <MessageCircleQuestion :size="21" />
      <div>
        <h2>Быстрый вопрос</h2>
        <small>Отдельно от теста</small>
      </div>
    </div>
    <Button variant="outline" @click="dialog?.showModal()"><Plus />Задать вопрос</Button>
  </div>
  <dialog class="sheet quick-editor" ref="dialog" aria-label="Быстрый вопрос">
    <div class="spread">
      <h2>{{ preview ? "Предпросмотр" : "Быстрый вопрос" }}</h2>
      <Button variant="ghost" size="icon" aria-label="Закрыть" @click="dialog?.close()"
        ><X
      /></Button>
    </div>
    <form v-if="!preview" class="stack" @submit.prevent="preview = true">
      <label
        >Тип вопроса<select v-model="type">
          <option v-for="(label, id) in types" :key="id" :value="id">{{ label }}</option>
        </select></label
      >
      <label
        >Вопрос<textarea
          v-model="text"
          rows="3"
          maxlength="10000"
          required
          placeholder="Введите вопрос"
        />
      </label>
      <template v-if="selectable">
        <p class="editor-hint">
          {{ type === "multiple" ? "Отметьте все верные варианты" : "Отметьте верный вариант" }}
        </p>
        <div v-for="(option, i) in choices" :key="i" class="quick-choice">
          <input
            :type="type === 'multiple' ? 'checkbox' : 'radio'"
            name="key"
            :aria-label="'Верный вариант ' + (i + 1)"
            :checked="correct.includes(i)"
            @change="toggle(i)"
          />
          <span v-if="type === 'boolean'">{{ option }}</span>
          <template v-else>
            <input
              v-model="options[i]"
              required
              maxlength="2000"
              :aria-label="'Вариант ' + (i + 1)"
              :placeholder="'Вариант ' + (i + 1)"
            />
            <Button
              type="button"
              size="icon"
              variant="ghost"
              v-if="choices.length > 2"
              :aria-label="'Удалить вариант ' + (i + 1)"
              @click="remove(i)"
              ><X
            /></Button>
          </template>
        </div>
        <Button v-if="type !== 'boolean'" type="button" variant="outline" @click="options.push('')"
          ><Plus />Добавить вариант</Button
        >
      </template>
      <label v-else-if="type === 'numeric'"
        >Правильное число<input v-model="value" required maxlength="200" inputmode="decimal"
      /></label>
      <label v-else
        >Эталон для проверки (необязательно)<textarea
          v-model="explanation"
          rows="2"
          maxlength="10000"
        />
      </label>
      <p v-if="error" role="alert">{{ error }}</p>
      <Button type="submit" :disabled="!text.trim() || (selectable && !correct.length)"
        >Предпросмотр</Button
      >
    </form>
    <div v-else class="stack">
      <small>Только для вас · {{ types[type] }}</small>
      <strong class="question-text">{{ text }}</strong>
      <template v-if="selectable"
        ><p v-for="(item, i) in choices" :key="i" class="answer-copy">
          {{ i + 1 }}. {{ item }}{{ correct.includes(i) ? " ✓" : "" }}
        </p></template
      >
      <p v-else class="answer-copy">
        {{ type === "numeric" ? "Верный ответ · " + value : explanation || "Ручная проверка" }}
      </p>
      <p class="editor-hint">Студенты увидят вопрос без подсказок. Текущий тест продолжится.</p>
      <div class="spread">
        <Button variant="outline" :disabled="busy" @click="preview = false">Изменить</Button
        ><Button :disabled="busy || !online" @click="publish">Опубликовать вопрос</Button>
      </div>
    </div>
  </dialog>
</template>
