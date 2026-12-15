<script setup lang="ts">
import { computed } from "vue";
import { Head, Link, usePage } from "@inertiajs/vue3";
import Brand from "@/components/Brand.vue";
import { buttonVariants } from "@/components/ui/button";
import type { SharedProps } from "@/types";
const props = defineProps<{ status: number }>();
const page = usePage<SharedProps>();
const messages: Record<number, [string, string]> = {
  403: ["Доступ закрыт", "Этот раздел доступен только владельцу данных."],
  404: ["Страница не найдена", "Проверьте ссылку или вернитесь в кабинет."],
  419: ["Сессия истекла", "Откройте страницу входа и повторите действие."],
  500: ["Не удалось открыть страницу", "Попробуйте ещё раз немного позже."],
  503: ["Сервис временно недоступен", "Подождите немного и повторите действие."],
};
const message = computed(
  () => messages[props.status] || ["Произошла ошибка", "Попробуйте открыть страницу заново."],
);
</script>
<template>
  <Head :title="message[0]" />
  <div class="container help-page">
    <Brand href="/login" />
    <main>
      <p class="error-code">{{ status }}</p>
      <h1>{{ message[0] }}</h1>
      <p>{{ message[1] }}</p>
      <Link
        :href="status === 419 || !page.props.auth?.user ? '/login' : '/classrooms'"
        :class="buttonVariants({ variant: 'outline' })"
        >{{ status === 419 || !page.props.auth?.user ? "К странице входа" : "В кабинет" }}</Link
      >
    </main>
  </div>
</template>
