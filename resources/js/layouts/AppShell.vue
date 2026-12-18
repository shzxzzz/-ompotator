<script setup lang="ts">
import { computed, ref } from "vue";
import { Link, usePage } from "@inertiajs/vue3";
import { Menu, X, LogOut, BookOpen, UsersRound, Files, ClipboardList, Archive } from "@lucide/vue";
import Brand from "@/components/Brand.vue";
import { Button } from "@/components/ui/button";
import type { SharedProps } from "@/types";
const page = usePage<SharedProps>();
const initials = computed(() =>
  page.props.auth.user?.name
    .trim()
    .split(/\s+/)
    .slice(0, 2)
    .map((word) => word.charAt(0))
    .join("")
    .toUpperCase(),
);
const menuOpen = ref(false);
const props = defineProps<{ archive?: boolean }>();
const activePath = computed(() => (props.archive ? "/archive" : page.url.split("?")[0]));
const links = [
  { icon: BookOpen, href: "/classrooms", label: "Занятия" },
  { icon: UsersRound, href: "/groups", label: "Группы" },
  { icon: Files, href: "/questions", label: "Банк вопросов" },
  { icon: ClipboardList, href: "/tests", label: "Тесты" },
  { icon: Archive, href: "/archive", label: "Архив" },
];
</script>
<template>
  <a class="skip-link" href="#content">К содержимому</a>
  <header class="app-header">
    <div class="container header-inner">
      <Brand />
      <Button
        class="mobile-menu"
        variant="ghost"
        size="icon"
        type="button"
        :aria-expanded="menuOpen"
        aria-controls="main-nav"
        :aria-label="menuOpen ? 'Закрыть меню' : 'Открыть меню'"
        @click="menuOpen = !menuOpen"
        ><X v-if="menuOpen" /><Menu v-else
      /></Button>
      <nav
        id="main-nav"
        class="main-nav"
        :class="{ open: menuOpen }"
        aria-label="Разделы кабинета"
        @keydown.esc="menuOpen = false"
      >
        <Link
          v-for="item in links"
          :key="item.href"
          :href="item.href"
          :aria-current="
            activePath === item.href || activePath.startsWith(item.href + '/') ? 'page' : undefined
          "
          @click="menuOpen = false"
          ><component :is="item.icon" aria-hidden="true" />{{ item.label }}</Link
        >
      </nav>
      <div class="account-nav">
        <Link
          href="/profile"
          :title="page.props.auth.user?.name"
          class="profile-link"
          :aria-current="activePath === '/profile' ? 'page' : undefined"
          ><span class="profile-initial" aria-hidden="true">{{ initials }}</span
          ><span class="sr-only">{{ page.props.auth.user?.name }}</span
          ><span class="sr-only">Профиль</span></Link
        ><Link
          href="/logout"
          method="post"
          as="button"
          class="logout-button"
          aria-label="Выйти из кабинета"
          ><LogOut aria-hidden="true"
        /></Link>
      </div>
    </div>
  </header>
  <main id="content" class="container workspace-main" tabindex="-1">
    <p v-if="page.props.flash.status" class="notice" role="status">{{ page.props.flash.status }}</p>
    <slot />
  </main>
  <footer class="container app-footer">
    <span>Кабинет преподавателя</span><Link href="/account-help">Помощь со входом</Link>
  </footer>
</template>
