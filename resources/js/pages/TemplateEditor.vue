<script setup lang="ts">
import { computed, ref, watch, nextTick, onScopeDispose } from "vue";
import { Head, Link, router, useForm } from "@inertiajs/vue3";
import {
  ArrowLeft,
  ArrowUp,
  ArrowDown,
  Trash2,
  X,
  Eye,
  Minus,
  Plus,
  ArrowUpRight,
} from "@lucide/vue";
import { Button } from "@/components/ui/button";
import { useEventListener } from "@vueuse/core";
import TopicSelect from "@/components/TopicSelect.vue";
import TopicManager from "@/components/TopicManager.vue";
import AppShell from "@/layouts/AppShell.vue";
import { questionChannel, types, type BankItem, type Topic } from "@/lib/bank";
const methods = { fixed: "Вручную", bank: "Из всего банка", topics: "По темам" };
type Template = {
  id: number;
  title: string;
  mode: string;
  method: keyof typeof methods;
  items: number[];
  count: number | null;
  quotas: { id: number; count: number }[];
  settings_json: { minutes: number | null; shuffle: boolean; no_return: boolean } | null;
};
const props = defineProps<{ template: Template | null; topics: Topic[]; questions: BankItem[] }>();
const t = props.template,
  settings = t?.settings_json;
const title = t ? "Редактирование теста" : "Новый тест";
const form = useForm({
  title: t?.title ?? "",
  mode: t?.mode ?? "self_paced",
  method: t?.method ?? "fixed",
  items: t?.items.slice() ?? ([] as number[]),
  count: t?.count ?? 1,
  quotas: props.topics.map((topic) => ({
    id: topic.id,
    count: t?.quotas.find((q) => q.id === topic.id)?.count ?? 0,
  })),
  shuffle: settings?.shuffle ?? false,
  no_return: settings?.no_return ?? false,
  minutes: settings?.minutes ?? (null as number | null),
});
const preview = ref<HTMLDialogElement>(),
  search = ref(""),
  filter = ref(0);
watch(
  () => props.topics,
  (topics) => {
    if (filter.value && !topics.some((topic) => topic.id === filter.value)) filter.value = 0;
    const counts = new Map(form.quotas.map((q) => [q.id, q.count]));
    form.quotas = topics.map(({ id }) => ({ id, count: counts.get(id) ?? 0 }));
  },
);
async function topicCreated(id: number) {
  await nextTick();
  document.getElementById("quota-" + id)?.focus();
}
let addingQuestion = false;
function refreshBank() {
  if (!addingQuestion) return;
  addingQuestion = false;
  router.reload({ only: ["questions", "topics"] });
}
if ("BroadcastChannel" in window) {
  const updates = new BroadcastChannel(questionChannel);
  updates.onmessage = refreshBank;
  onScopeDispose(() => updates.close());
} else {
  useEventListener(window, "focus", refreshBank);
}
const names = computed(() => new Map(props.topics.map((topic) => [topic.id, topic.name])));
const bank = computed(() => new Map(props.questions.map((q) => [q.id, q])));
const filtered = computed(() =>
  props.questions.filter(
    (q) =>
      (!filter.value || q.topic_id === filter.value) &&
      q.text.toLocaleLowerCase().includes(search.value.trim().toLocaleLowerCase()),
  ),
);
const self = computed(() => form.mode === "self_paced");
const quotas = computed(() => form.quotas.filter((q) => q.count > 0));
const total = computed(() =>
  form.method === "fixed"
    ? form.items.length
    : form.method === "bank"
      ? Number(form.count)
      : quotas.value.reduce((n, q) => n + Number(q.count), 0),
);
const sizes = computed(() => {
  const counts = new Map<number, number>();
  for (const q of props.questions) counts.set(q.topic_id, (counts.get(q.topic_id) ?? 0) + 1);
  return counts;
});
const issue = computed(() => {
  if (form.method === "fixed" && form.items.some((id) => !bank.value.has(id)))
    return "Удалите недоступные вопросы из состава.";
  if (form.method === "bank" && form.count > props.questions.length)
    return "В банке недостаточно вопросов. Уменьшите количество.";
  if (form.method === "topics") {
    for (const q of form.quotas) {
      if (q.count < 0 || (q.count && !Number.isInteger(q.count)))
        return "Введите целое неотрицательное количество.";
      if (q.count > (sizes.value.get(q.id) ?? 0))
        return (
          "Недостаточно вопросов по теме «" +
          names.value.get(q.id) +
          "». Доступно " +
          (sizes.value.get(q.id) ?? 0) +
          "."
        );
    }
  }
  if (!Number.isInteger(total.value) || total.value < 1) return "Нужен хотя бы один вопрос.";
  return "";
});
function move(i: number, by: number) {
  const order = form.items;
  const id = order[i];
  if (id !== undefined) {
    order.splice(i, 1);
    order.splice(i + by, 0, id);
  }
}
function save() {
  if (issue.value) return;
  form
    .transform((data) => ({
      ...data,
      items: data.method === "fixed" ? data.items : [],
      quotas: data.method === "topics" ? quotas.value : [],
      minutes: self.value ? data.minutes : null,
    }))
    .submit(t ? "patch" : "post", t ? "/tests/" + t.id : "/tests", { preserveScroll: "errors" });
}
function destroy() {
  if (t && confirm("Удалить шаблон? Уже проведённые тесты сохранятся."))
    router.delete("/tests/" + t.id);
}
</script>
<template>
  <Head :title="title" /><AppShell>
    <Link href="/tests" class="editor-back"><ArrowLeft />Тесты</Link>
    <div class="editor-head">
      <h1>{{ title }}</h1>
      <Button v-if="t" variant="ghost" @click="destroy"><Trash2 />Удалить</Button>
    </div>
    <div class="editor-grid">
      <section class="stack editor-main">
        <label
          >Название теста<input
            id="test-title"
            v-model="form.title"
            maxlength="150"
            placeholder="Например, Теория графов"
        /></label>
        <div class="stack">
          <h2>Состав теста</h2>
          <div class="method-tabs">
            <button
              v-for="(label, key) in methods"
              :key="key"
              :aria-pressed="form.method === key"
              @click="
                form.method = key;
                form.clearErrors();
              "
            >
              {{ label }}
            </button>
          </div>
          <p v-if="!questions.length && (form.method === 'bank' || !topics.length)">
            Банк пока пуст.
            <a
              class="detail-link"
              href="/questions/new"
              target="_blank"
              rel="noopener"
              @click="addingQuestion = true"
              >Добавить вопрос ↗</a
            >
          </p>
          <template v-if="form.method === 'fixed'">
            <div v-if="questions.length || form.items.length" class="picked">
              <p v-if="!form.items.length" class="editor-hint">
                Выберите вопросы ниже. Здесь можно изменить их порядок.
              </p>
              <div class="picked-line" v-for="(id, i) in form.items" :key="id">
                <span>{{ i + 1 }}</span
                ><span>{{ bank.get(id)?.text ?? "Вопрос удалён из банка" }}</span>
                <button
                  :disabled="i === 0"
                  :aria-label="'Выше, вопрос ' + (i + 1)"
                  @click="move(i, -1)"
                >
                  <ArrowUp />
                </button>
                <button
                  :disabled="i === form.items.length - 1"
                  :aria-label="'Ниже, вопрос ' + (i + 1)"
                  @click="move(i, 1)"
                >
                  <ArrowDown />
                </button>
                <button :aria-label="'Убрать вопрос ' + (i + 1)" @click="form.items.splice(i, 1)">
                  <X />
                </button>
              </div>
            </div>
            <div class="editor-pair">
              <label
                >Поиск вопросов<input type="search" v-model="search" placeholder="Найти вопрос"
              /></label>
              <TopicSelect
                all
                v-model="filter"
                :topics="topics"
                @update:model-value="search = ''"
              />
            </div>
            <p v-if="filter && !sizes.has(filter)" class="editor-hint">
              В теме пока нет вопросов.
              <a
                class="topic-add"
                :href="'/questions/new?topic=' + filter"
                target="_blank"
                rel="noopener"
                @click="addingQuestion = true"
                >Добавить вопрос <ArrowUpRight
              /></a>
            </p>
            <div v-else-if="questions.length" class="question-picker">
              <label v-for="q in filtered" :key="q.id" class="choice">
                <input type="checkbox" v-model="form.items" :value="q.id" /><span
                  >{{ q.text
                  }}<small>{{ names.get(q.topic_id) }} · {{ types[q.type] }}</small></span
                ></label
              >
              <p v-if="questions.length && !filtered.length" class="editor-hint">
                По вашему запросу ничего не найдено.
              </p>
            </div>
          </template>
          <label v-else-if="form.method === 'bank'"
            >Сколько вопросов выбрать из банка<input
              type="number"
              id="sample-count"
              min="1"
              v-model="form.count"
            /><span class="editor-hint">Доступно {{ questions.length }}</span></label
          >
          <template v-else>
            <div class="quota-head">
              <p class="editor-hint">Сколько вопросов взять из каждой темы?</p>
              <TopicManager inline :topics="topics" @created="topicCreated" />
            </div>
            <div class="quotas">
              <div
                v-for="q in form.quotas"
                :key="q.id"
                :id="'quota-' + q.id"
                tabindex="-1"
                class="quota-line choice"
              >
                <span
                  >{{ names.get(q.id)
                  }}<small v-if="sizes.has(q.id)">В банке · {{ sizes.get(q.id) }}</small>
                  <a
                    v-else
                    class="topic-add"
                    :href="'/questions/new?topic=' + q.id"
                    target="_blank"
                    rel="noopener"
                    @click="addingQuestion = true"
                    >Добавить вопрос <ArrowUpRight /></a
                ></span>
                <div class="stepper">
                  <button
                    :disabled="!q.count"
                    :aria-label="'Уменьшить — ' + names.get(q.id)"
                    @click="q.count--"
                  >
                    <Minus />
                  </button>
                  <input
                    type="number"
                    min="0"
                    :readonly="!sizes.has(q.id)"
                    :max="sizes.get(q.id) ?? 0"
                    v-model="q.count"
                    :aria-label="names.get(q.id)"
                  />
                  <button
                    :disabled="q.count >= (sizes.get(q.id) ?? 0)"
                    :aria-label="'Увеличить — ' + names.get(q.id)"
                    @click="q.count = Number(q.count) + 1"
                  >
                    <Plus />
                  </button>
                </div>
              </div>
            </div>
          </template>
        </div>
        <section class="stack editor-settings">
          <h2>Режим проведения</h2>
          <div class="method-tabs">
            <button :aria-pressed="self" @click="form.mode = 'self_paced'">Самостоятельный</button>
            <button :aria-pressed="!self" @click="form.mode = 'teacher_led'">
              С преподавателем
            </button>
          </div>
          <template v-if="self">
            <p class="editor-hint" v-if="form.method !== 'fixed'">
              Состав выбирается отдельно для каждого студента, без повторов внутри варианта.
            </p>
            <label class="choice"
              ><input type="checkbox" v-model="form.shuffle" />Перемешать вопросы</label
            >
            <label class="choice"
              ><input type="checkbox" v-model="form.no_return" />Запретить возврат к предыдущим
              вопросам</label
            >
            <label
              >Время на попытку в минутах<input
                type="number"
                v-model="form.minutes"
                min="1"
                placeholder="Без ограничения"
            /></label>
          </template>
          <p v-else class="editor-hint">
            У всех студентов общий набор вопросов. Вы открываете их по одному, без таймера попытки.
          </p>
        </section>
      </section>
      <aside class="editor-side stack">
        <section class="proof test-proof">
          <div class="proof-top">
            <span>Шаблон теста</span
            ><span>{{ self ? "Самостоятельный" : "С преподавателем" }}</span>
          </div>
          <div class="proof-body stack">
            <h2>{{ form.title.trim() || "Без названия" }}</h2>
            <div class="test-stat" aria-live="polite">
              <div><strong>{{ total || 0 }}</strong>Вопросов</div>
              <div><strong>{{ total || 0 }}</strong>Макс. баллов</div>
            </div>
            <p>
              {{ methods[form.method] }} ·
              {{ self && form.minutes ? form.minutes + " мин" : "Без таймера" }}
            </p>
            <small v-if="self"
              >{{ form.shuffle ? "С перемешиванием" : "По порядку" }} ·
              {{ form.no_return ? "Без возврата" : "С возвратом" }}</small
            >
          </div>
        </section>
        <p v-if="issue" class="editor-hint" role="status">{{ issue }}</p>
        <p v-if="form.hasErrors" role="alert">{{ Object.values(form.errors)[0] }}</p>
        <Button variant="outline" :disabled="!!issue" @click="preview?.showModal()"
          ><Eye />Предпросмотр</Button
        >
        <Button :disabled="form.processing || !!issue" @click="save">Сохранить тест</Button>
      </aside>
    </div>
    <dialog class="sheet test-preview" ref="preview" aria-label="Предпросмотр">
      <div class="spread">
        <h2>Предпросмотр</h2>
        <Button size="icon" variant="ghost" aria-label="Закрыть" @click="preview?.close()"
          ><X
        /></Button>
      </div>
      <div class="stack">
        <strong>{{ form.title || "Без названия" }}</strong>
        <p>Вопросов · {{ total }}. По одному баллу за каждый.</p>
        <p>
          {{ self ? "Самостоятельный режим" : "Общий набор с преподавателем"
          }}{{ self && form.minutes ? " · " + form.minutes + " мин" : "" }}
        </p>
        <template v-if="form.method === 'fixed'">
          <div v-for="(id, i) in form.items" :key="id" class="stack preview-question">
            <small>{{ i + 1 }} · {{ names.get(bank.get(id)?.topic_id ?? 0) }}</small>
            <strong class="question-text">{{ bank.get(id)?.text }}</strong>
            <div v-for="answer in bank.get(id)?.options_json" :key="answer" class="proof-option">
              <i :class="{ square: bank.get(id)?.type === 'multiple' }" />{{ answer }}
            </div>
            <p v-if="!bank.get(id)?.options_json" class="editor-hint">
              {{ bank.get(id)?.type === "numeric" ? "Численный ответ" : "Короткий ответ" }}
            </p>
          </div>
        </template>
        <template v-else>
          <p>
            {{
              self
                ? "Для каждого студента будет выбран свой вариант."
                : "Для всех студентов будет выбран один общий вариант."
            }}
          </p>
          <p v-if="form.method === 'bank'">
            Из всего банка · {{ form.count }} из {{ questions.length }}
          </p>
          <p v-else v-for="q in quotas" :key="q.id">
            {{ names.get(q.id) }} · {{ q.count }} из {{ sizes.get(q.id) }}
          </p>
        </template>
      </div>
    </dialog>
  </AppShell>
</template>
