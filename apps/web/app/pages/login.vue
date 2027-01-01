<script setup lang="ts">
definePageMeta({ layout: 'account' })
useSeoMeta({ title: 'Log in - InvoiceDesk' })

const route = useRoute()
const { fieldErrors, requestError, isPending, logIn } = useLogin()
const form = reactive({ email: '', password: '' })

async function submit() {
  if (await logIn(form.email, form.password)) {
    await navigateTo(safeNextPath(route.query.next), { replace: true })
  }
}
</script>

<template>
  <section>
    <h1>Log in</h1>
    <AccountForm
      submit-label="Log in"
      pending-label="Logging in…"
      :is-pending="isPending"
      :request-error="requestError"
      @submit="submit"
    >
      <FormField
        v-model="form.email"
        name="email"
        label="Email"
        type="email"
        required
        :maxlength="255"
        autocomplete="username"
        :errors="fieldErrors.email"
      />
      <FormField
        v-model="form.password"
        name="password"
        label="Password"
        type="password"
        required
        :maxlength="255"
        autocomplete="current-password"
        :errors="fieldErrors.password"
      />
    </AccountForm>
    <NuxtLink to="/forgot-password">
      Forgot your password?
    </NuxtLink>
  </section>
</template>
