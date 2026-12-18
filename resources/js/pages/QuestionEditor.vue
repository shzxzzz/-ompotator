<script setup lang="ts">
import { computed, watch } from "vue";
import { Head, Link, router, useForm, usePage } from "@inertiajs/vue3";
import { ArrowLeft, Plus, X, Trash2 } from "@lucide/vue";
import AppShell from "@/layouts/AppShell.vue";
import { Button } from "@/components/ui/button";
import TopicSelect from "@/components/TopicSelect.vue";
import { questionChannel, types, type BankItem, type Topic } from "@/lib/bank";
const props = defineProps<{
  topics: Topic[];
  question:
    | (BankItem & {
        key_json: { indices?: number[]; value?: string } | null;
        explanation: string | null;
      })
    | null;
}>();
const q = props.question;
const title = q ? "Редактирование вопроса" : "Новый вопрос";
const initialTopic = Number(new URLSearchParams(usePage().url.split("?")[1]).get("topic"));
const form = useForm({
  topic_id:
    q?.topic_id ??
    props.topics.find((topic) => topic.id === initialTopic)?.id ??
    props.topics[0]?.id ??
    0,
  type: q?.type ?? "single",
  text: q?.text ?? "",
  options: q?.type !== "boolean" && q?.options_json ? q.options_json.slice() : ["", ""],
  correct: q?.key_json?.indices ?? ([] as number[]),
  value: q?.key_json?.value ?? "",
  explanation: q?.explanation ?? "",
});
const choices = computed(() => (form.type === "boolean" ? ["Верно", "Неверно"] : form.options));
const closed = computed(() => ["single", "multiple", "boolean"].includes(form.type));
watch(
  () => form.type,
  () => {
    form.correct = [];
    form.clearErrors();
  },
);
function choose(i: number) {
  if (form.type !== "multiple") form.correct = [i];
  else if (form.correct.includes(i)) form.correct = form.correct.filter((n) => n !== i);
  else form.correct.push(i);
}
function remove(i: number) {
  form.options.splice(i, 1);
  form.correct = form.correct.filter((n) => n !== i).map((n) => (n > i ? n - 1 : n));
}
function save() {
  if (!form.topic_id) {
    form.setError("topic_id", "Добавьте тему для вопроса.");
    return;
  }
  form.submit(q ? "patch" : "post", q ? "/questions/" + q.id : "/questions", {
    preserveScroll: "errors",
    onSuccess: () => {
      if (!("BroadcastChannel" in window)) return;
      const updates = new BroadcastChannel(questionChannel);
      updates.postMessage("saved");
      updates.close();
    },
  });
}
function destroy() {
  if (
    q &&
    confirm(
      "Удалить вопрос из банка? В фиксированных шаблонах его потребуется заменить. Уже проведённые тесты не изменятся.",
    )
  )
    router.delete("/questions/" + q.id);
}
</script>
<template>
  <Head :title="title" /><AppShell>
    <Link href="/questions" class="editor-back"><ArrowLeft />Банк вопросов</Link>
    <div class="editor-head">
      <h1>{{ title }}</h1>
      <Button v-if="q" variant="ghost" @click="destroy"><Trash2 />Удалить</Button>
    </div>
    <div class="editor-grid">
      <section class="stack editor-main">
        <div class="editor-pair">
          <TopicSelect
            v-model="form.topic_id"
            :topics="topics"
            @update:model-value="form.clearErrors('topic_id')"
          />
          <label
            >Тип вопроса<select v-model="form.type" id="type">
              <option v-for="(label, key) in types" :key="key" :value="key">{{ label }}</option>
            </select></label
          >
        </div>
        <label
          >Вопрос<textarea
            v-model="form.text"
            id="prompt"
            rows="4"
            maxlength="10000"
            placeholder="Введите текст вопроса"
          ></textarea>
        </label>
        <div v-if="closed" class="stack">
          <h2>Варианты ответа</h2>
          <p class="editor-hint">
            {{
              form.type === "multiple"
                ? "Отметьте все правильные ответы."
                : "Отметьте один правильный ответ."
            }}
          </p>
          <div class="option-line" v-for="(option, i) in choices" :key="i">
            <input
              :type="form.type === 'multiple' ? 'checkbox' : 'radio'"
              name="keys"
              :checked="form.correct.includes(i)"
              :aria-label="'Правильный вариант ' + (i + 1)"
              @change="choose(i)"
            />
            <button v-if="form.type === 'boolean'" @click="choose(i)">{{ option }}</button>
            <template v-else>
              <input
                type="text"
                :aria-label="'Вариант ' + (i + 1)"
                v-model="form.options[i]"
                :placeholder="'Вариант ' + (i + 1)"
                maxlength="2000"
              />
              <Button
                variant="ghost"
                size="icon"
                :disabled="choices.length <= 2"
                :aria-label="'Удалить вариант ' + (i + 1)"
                @click="remove(i)"
                ><X
              /></Button>
            </template>
          </div>
          <Button
            v-if="form.type !== 'boolean'"
            variant="outline"
            class="justify-self-start"
            @click="form.options.push('')"
            ><Plus />Добавить вариант</Button
          >
        </div>
        <label v-else-if="form.type === 'numeric'"
          >Правильное число<input
            v-model="form.value"
            inputmode="decimal"
            placeholder="Например, -2,5"
            maxlength="200"
          />
          <span class="editor-hint"
            >Можно использовать точку или запятую. Ответ проверяется без округления.</span
          ></label
        >
        <label v-else
          >Эталон для преподавателя<textarea
            v-model="form.explanation"
            rows="3"
            maxlength="10000"
            placeholder="Необязательно"
          ></textarea
          ><span class="editor-hint">Короткий ответ проверяется вручную.</span></label
        >
      </section>
      <aside class="editor-side stack">
        <section class="proof">
          <div class="proof-top"><span>Вид студента</span><span>1 балл</span></div>
          <div class="proof-body stack">
            <strong class="question-text">{{ form.text || "Текст вопроса" }}</strong>
            <template v-if="closed"
              ><div v-for="(answer, i) in choices" :key="i" class="proof-option">
                <i :class="{ square: form.type === 'multiple' }" />{{
                  answer || "Вариант " + (i + 1)
                }}
              </div></template
            >
            <div v-else class="answer-line">
              {{ form.type === "numeric" ? "Введите число" : "Ваш ответ" }}
            </div>
          </div>
        </section>
        <p role="alert" v-if="form.hasErrors">{{ Object.values(form.errors)[0] }}</p>
        <Button @click="save" :disabled="form.processing">Сохранить вопрос</Button>
      </aside>
    </div></AppShell
  >
</template>
