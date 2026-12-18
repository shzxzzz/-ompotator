<script setup lang="ts">
import { computed, ref, watch } from "vue";
import { Head, Link, router } from "@inertiajs/vue3";
import {
  BookOpen,
  Users,
  Files,
  ClipboardList,
  Archive,
  Search,
  X,
  Plus,
  ChevronRight,
  CircleDot,
  ListChecks,
  ToggleLeft,
  Hash,
  TextCursorInput,
  UserRound,
  Presentation,
} from "@lucide/vue";
import TopicManager from "@/components/TopicManager.vue";
import WorkspaceActions from "@/components/WorkspaceActions.vue";
import AppShell from "@/layouts/AppShell.vue";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import type { Section } from "@/types";
interface Item {
  id: number;
  topic_id?: number;
  title?: string;
  name?: string;
  text?: string;
  type?: string;
  mode?: string;
  status?: string;
  ended_at?: string | null;
  created_at: string;
}
interface Pagination {
  data: Item[];
  total: number;
  from: number | null;
  to: number | null;
  last_page: number;
  links: { url: string | null; label: string; active: boolean }[];
}
const props = defineProps<{
  groups: { id: number; name: string }[];
  preview: {
    key: string;
    rows: { line: number; name: string; group: string; duplicate: boolean; error: string | null }[];
  } | null;
  section: Section;
  items: Pagination;
  topics: { id: number; name: string }[];
  filters: { q: string; topic: number };
}>();
const sections = {
  classrooms: {
    title: "Занятия",
    empty: "Активных занятий пока нет",
    detail: "Здесь будут комнаты занятий, которые вы проводите.",
    icon: BookOpen,
    column: "Занятие",
  },
  groups: {
    title: "Группы",
    empty: "Групп пока нет",
    detail: "Здесь будут ваши группы и списки студентов.",
    icon: Users,
    column: "Группа",
  },
  questions: {
    title: "Банк вопросов",
    empty: "Банк вопросов пока пуст",
    detail: "Здесь будут вопросы, подготовленные вами для тестов.",
    icon: Files,
    column: "Вопрос",
  },
  tests: {
    title: "Тесты",
    empty: "Тестов пока нет",
    detail: "Здесь будут ваши шаблоны для проведения тестирования.",
    icon: ClipboardList,
    column: "Тест",
  },
  archive: {
    title: "Архив",
    empty: "Архив пока пуст",
    detail: "Завершённые занятия сохраняются здесь вместе с результатами.",
    icon: Archive,
    column: "Занятие",
  },
};
const topicNames = computed(() => new Map(props.topics.map((topic) => [topic.id, topic.name])));
const config = computed(() => sections[props.section]);
const topic = ref(props.filters.topic);
watch(
  () => props.filters.topic,
  (n) => (topic.value = n),
);
const search = ref(props.filters.q);
const searching = ref(false);
watch(
  () => props.filters.q,
  (q) => {
    search.value = q;
  },
);
function deletionDate(item: Item) {
  if (!item.ended_at) return "";
  const date = new Date(item.ended_at);
  date.setUTCDate(date.getUTCDate() + 365);
  return date.getTime() - Date.now() <= 30 * 86400000
    ? date.toLocaleDateString("ru-RU", { timeZone: "Europe/Moscow" })
    : "";
}
function applySearch(clear = false) {
  if (clear) {
    search.value = "";
    topic.value = 0;
  }
  router.get(
    `/${props.section}`,
    { q: search.value.trim() || undefined, topic: topic.value || undefined },
    {
      preserveState: true,
      preserveScroll: true,
      replace: true,
      onStart: () => {
        searching.value = true;
      },
      onFinish: () => {
        searching.value = false;
      },
    },
  );
}
const symbols: Record<string, typeof CircleDot> = {
  single: CircleDot,
  multiple: ListChecks,
  boolean: ToggleLeft,
  numeric: Hash,
  text: TextCursorInput,
  self_paced: UserRound,
  teacher_led: Presentation,
};
const typeNames: Record<string, string> = {
  single: "Один вариант",
  multiple: "Несколько вариантов",
  boolean: "Верно / неверно",
  text: "Текстовый ответ",
  numeric: "Численный ответ",
  self_paced: "Самостоятельный",
  teacher_led: "С преподавателем",
  active: "Активно",
  ended: "Завершено",
};
function date(value: string) {
  return new Intl.DateTimeFormat("ru-RU", { timeZone: "Europe/Moscow" }).format(new Date(value));
}
function pageLabel(label: string) {
  return label.replace(/&laquo;|&raquo;/g, "").trim();
}
</script>
<template>
  <Head :title="config.title" /><AppShell>
    <section :aria-label="config.title" class="register">
      <header class="register-heading">
        <h1>
          {{ config.title }}
          <span :aria-label="(filters.q || filters.topic ? 'Найдено ' : 'Всего ') + items.total">{{
            items.total
          }}</span>
        </h1>
        <WorkspaceActions
          v-if="section === 'groups' || section === 'classrooms'"
          :section="section"
          :groups="groups"
          :preview="preview"
        />
        <div v-if="section === 'questions' || section === 'tests'" class="tools">
          <TopicManager v-if="section === 'questions'" :topics="topics" />
          <Button as-child
            ><Link :href="'/' + section + '/new'"
              ><Plus />{{ section === "questions" ? "Новый вопрос" : "Новый тест" }}</Link
            ></Button
          >
        </div>
      </header>
      <form class="list-toolbar" role="search" @submit.prevent="applySearch()">
        <div class="search-field">
          <Search aria-hidden="true" /><Input
            id="workspace-search"
            v-model="search"
            type="search"
            name="q"
            :aria-label="`Поиск: ${config.title.toLowerCase()}`"
            :placeholder="section === 'questions' ? 'Поиск по тексту' : 'Поиск по названию'"
            maxlength="100"
          />
        </div>
        <select
          class="topic-filter"
          v-if="section === 'questions'"
          aria-label="Фильтр по теме"
          v-model="topic"
          @change="applySearch()"
        >
          <option :value="0">Все темы</option>
          <option v-for="t in topics" :key="t.id" :value="t.id">{{ t.name }}</option>
        </select>
        <Button variant="outline" type="submit" :disabled="searching">{{
          searching ? "Ищем…" : "Найти"
        }}</Button
        ><Button
          size="icon"
          aria-label="Сбросить фильтры"
          title="Сбросить фильтры"
          :class="{ invisible: !filters.q && !filters.topic }"
          :disabled="!filters.q && !filters.topic"
          variant="ghost"
          type="button"
          @click="applySearch(true)"
          ><X aria-hidden="true"
        /></Button>
      </form>
      <div v-if="items.data.length === 0" class="empty-state" role="status">
        <component :is="config.icon" aria-hidden="true" />
        <h2>{{ filters.q || filters.topic ? "Ничего не найдено" : config.empty }}</h2>
        <p>
          {{ filters.q || filters.topic ? "Измените запрос или сбросьте поиск." : config.detail }}
        </p>
        <Button
          v-if="filters.q || filters.topic"
          variant="outline"
          type="button"
          @click="applySearch(true)"
          >Сбросить поиск</Button
        >
      </div>
      <table v-else class="data-table" :class="{ 'bank-list': section === 'questions' }">
        <caption class="sr-only">
          {{ config.title }}
        </caption>
        <thead>
          <tr>
            <th scope="col">{{ config.column }}</th>
            <th v-if="section === 'questions'" class="topic-column" scope="col">Тема</th>
            <th
              v-if="section === 'questions' || section === 'tests' || section === 'archive'"
              scope="col"
            >
              {{ section === "questions" ? "Тип" : section === "tests" ? "Режим" : "Состояние" }}
            </th>
            <th scope="col">Дата</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(item, index) in items.data" :key="item.id">
            <td>
              <span class="entry-no" aria-hidden="true">{{
                String((items.from ?? 1) + index).padStart(2, "0")
              }}</span>
              <Link
                class="detail-link"
                :href="'/' + (section === 'archive' ? 'classrooms' : section) + '/' + item.id"
                >{{ item.title || item.name || item.text }}</Link
              >
              <small v-if="section === 'archive' && deletionDate(item)" class="bank-topic"
                >Автоудаление {{ deletionDate(item) }}</small
              >
              <small v-if="item.topic_id" class="bank-topic mobile-topic">{{
                topicNames.get(item.topic_id ?? 0)
              }}</small>
            </td>
            <td v-if="section === 'questions'" class="topic-column">
              {{ topicNames.get(item.topic_id ?? 0) }}
            </td>
            <td v-if="section === 'questions' || section === 'tests' || section === 'archive'">
              <span class="entry-type"
                ><component
                  v-if="symbols[item.type || item.mode || '']"
                  :is="symbols[item.type || item.mode || '']"
                  aria-hidden="true"
                />{{ typeNames[item.type || item.mode || item.status || ""] || "" }}</span
              >
            </td>
            <td>
              {{ date(item.created_at) }} <ChevronRight class="entry-arrow" aria-hidden="true" />
            </td>
          </tr>
        </tbody>
      </table>
      <nav v-if="items.last_page > 1" class="pagination" aria-label="Страницы списка">
        <template v-for="(link, index) in items.links" :key="index"
          ><Link
            v-if="link.url"
            :href="link.url"
            :aria-current="link.active ? 'page' : undefined"
            >{{ pageLabel(link.label) }}</Link
          ><span v-else aria-disabled="true">{{ pageLabel(link.label) }}</span></template
        >
      </nav>
      <p v-if="items.data.length" class="table-foot">
        Показано {{ items.from }}–{{ items.to }} из {{ items.total }}
      </p>
    </section></AppShell
  >
</template>
