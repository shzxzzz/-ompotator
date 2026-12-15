<script setup lang="ts">
import { Head, Link } from "@inertiajs/vue3";
import Brand from "@/components/Brand.vue";
import { buttonVariants } from "@/components/ui/button";
</script>
<template>
  <Head title="Помощь со входом" />
  <div class="container help-page">
    <Brand href="/login" />
    <main>
      <h1>Помощь со входом</h1>
      <section>
        <h2>Вы преподаватель?</h2>
        <p>
          Аккаунт создаёт администратор сервиса. Если вы ещё не получили доступ или забыли пароль,
          обратитесь к нему. После восстановления прежние сессии завершатся.
        </p>
      </section>
      <section>
        <h2>Вы студент?</h2>
        <p>
          Аккаунт и пароль не нужны. Откройте ссылку или QR-код занятия, который предоставил
          преподаватель.
        </p>
      </section>
      <Link href="/login" :class="buttonVariants({ variant: 'outline' })">Вернуться ко входу</Link>
    </main>
  </div>
</template>
