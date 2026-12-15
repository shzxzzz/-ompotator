<script setup lang="ts">
import { Head, Link, useForm, usePage } from "@inertiajs/vue3";
import { ArrowUpRight } from "@lucide/vue";
import Brand from "@/components/Brand.vue";

import FormField from "@/components/FormField.vue";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import type { SharedProps } from "@/types";
const page = usePage<SharedProps>();
const form = useForm({ email: "", password: "" });
function submit() {
  form.post("/login", { onFinish: () => form.reset("password") });
}
</script>
<template>
  <Head title="Вход" />
  <div class="auth-page">
    <header class="container auth-header">
      <Brand href="/login" /><Link href="/account-help"
        >Помощь со входом <ArrowUpRight aria-hidden="true"
      /></Link>
    </header>
    <main class="container auth-main">
      <aside class="auth-context">
        <div class="graph" aria-hidden="true"></div>
        <div>
          <h2>Вы студент?</h2>
          <p>
            Откройте ссылку занятия или отсканируйте QR-код преподавателя. Входить в аккаунт не
            нужно.
          </p>
        </div>
      </aside>
      <section class="login-panel" aria-labelledby="login-title">
        <h1 id="login-title">Вход для преподавателя</h1>
        <p v-if="page.props.flash.status" class="notice" role="status">
          {{ page.props.flash.status }}
        </p>
        <form class="form-stack" @submit.prevent="submit">
          <FormField id="email" label="Email" :error="form.errors.email"
            ><Input
              id="email"
              v-model="form.email"
              type="email"
              name="email"
              autocomplete="username"
              required
              autofocus
              :aria-invalid="!!form.errors.email"
              aria-describedby="email-help" /></FormField
          ><FormField id="password" label="Пароль" :error="form.errors.password"
            ><Input
              id="password"
              v-model="form.password"
              type="password"
              name="password"
              autocomplete="current-password"
              required
              :aria-invalid="!!form.errors.password"
              aria-describedby="password-help" /></FormField
          ><Button type="submit" :disabled="form.processing" class="full-width">{{
            form.processing ? "Входим…" : "Войти в кабинет"
          }}</Button>
        </form>
      </section>
    </main>
  </div>
</template>
