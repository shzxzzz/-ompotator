<script setup lang="ts">
import { Head, useForm, usePage } from "@inertiajs/vue3";
import AppShell from "@/layouts/AppShell.vue";
import FormField from "@/components/FormField.vue";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import type { SharedProps } from "@/types";
const user = usePage<SharedProps>().props.auth.user!;
const form = useForm({ name: user.name, email: user.email, current_password: "" });
function submit() {
  form.patch("/profile", { preserveScroll: true, onFinish: () => form.reset("current_password") });
}
</script>
<template>
  <Head title="Профиль" /><AppShell
    ><header class="page-heading">
      <div>
        <h1>Профиль</h1>
        <p>Данные вашего аккаунта преподавателя.</p>
      </div>
    </header>
    <div class="profile-grid">
      <form class="form-stack" @submit.prevent="submit">
        <FormField id="name" label="Имя" :error="form.errors.name"
          ><Input
            id="name"
            v-model="form.name"
            name="name"
            autocomplete="name"
            required
            maxlength="100"
            :aria-invalid="!!form.errors.name"
            aria-describedby="name-help" /></FormField
        ><FormField id="email" label="Email" :error="form.errors.email"
          ><Input
            id="email"
            v-model="form.email"
            type="email"
            name="email"
            autocomplete="email"
            required
            maxlength="254"
            :aria-invalid="!!form.errors.email"
            aria-describedby="email-help" /></FormField
        ><FormField
          id="current_password"
          label="Текущий пароль"
          :error="form.errors.current_password"
          hint="Подтвердите пароль, чтобы сохранить изменения."
          ><Input
            id="current_password"
            v-model="form.current_password"
            type="password"
            name="current_password"
            autocomplete="current-password"
            required
            :aria-invalid="!!form.errors.current_password"
            aria-describedby="current_password-help" /></FormField
        ><Button type="submit" :disabled="form.processing">{{
          form.processing ? "Сохраняем…" : "Сохранить изменения"
        }}</Button>
      </form>
      <aside class="profile-note">
        <h2>Доступ к кабинету</h2>
        <p>
          Для смены или восстановления пароля обратитесь к администратору сервиса. После
          восстановления потребуется войти заново на всех устройствах.
        </p>
      </aside>
    </div></AppShell
  >
</template>
