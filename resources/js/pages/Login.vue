<script setup lang="ts">
import { Head, Link, useForm, usePage } from "@inertiajs/vue3";
import { ref } from "vue";
import { ArrowUpRight, Eye, EyeOff, ArrowRight } from "@lucide/vue";
import Brand from "@/components/Brand.vue";

import FormField from "@/components/FormField.vue";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import type { SharedProps } from "@/types";
const page = usePage<SharedProps>();
const visible = ref(false);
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
        <img class="login-art" src="../../images/notebook.svg" alt="" />
        <div>
          <h2>Студентам</h2>
          <p>Откройте ссылку преподавателя или отсканируйте QR-код занятия. Аккаунт не нужен.</p>
        </div>
      </aside>
      <section class="login-panel" aria-labelledby="login-title">
        <h1 id="login-title">Вход для преподавателя</h1>
        <p v-if="page.props.flash.status" class="notice" role="status">
          {{ page.props.flash.status }}
        </p>
        <form class="form-stack" @submit.prevent="submit">
          <FormField id="email" label="Электронная почта" :error="form.errors.email"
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
            ><div class="secret-field">
              <Input
                id="password"
                v-model="form.password"
                :type="visible ? 'text' : 'password'"
                name="password"
                autocomplete="current-password"
                required
                :aria-invalid="!!form.errors.password"
                aria-describedby="password-help"
              /><button
                type="button"
                :aria-label="visible ? 'Скрыть пароль' : 'Показать пароль'"
                @click="visible = !visible"
              >
                <EyeOff v-if="visible" /><Eye v-else />
              </button></div></FormField
          ><Button type="submit" :disabled="form.processing" class="full-width"
            >{{ form.processing ? "Входим…" : "Войти в кабинет" }}<ArrowRight
          /></Button>
        </form>
      </section>
    </main>
  </div>
</template>
