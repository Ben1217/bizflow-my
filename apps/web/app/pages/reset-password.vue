<script setup lang="ts">
definePageMeta({ layout: 'account' })
// The address has the token, so it must not reach another website.
useSeoMeta({ title: 'Set a new password - InvoiceDesk', referrer: 'same-origin' })

const { fieldErrors, requestError, isPending, send } = useRecordRequests('password')
const form = reactive({ password: '', password_confirmation: '' })
const isChanged = ref(false)

// After the #, so that the token never reaches a server log. See app/Mail/PasswordResetLink.php.
const route = useRoute()
const link = computed(() => {
  const [, token, email] = /^#token=([^&]+)&email=(.+)$/.exec(route.hash) ?? []
  return token && email ? { token, email } : undefined
})

async function submit() {
  isChanged.value = await send('/api/auth/reset-password', 'POST', { ...link.value, ...form }, { action: 'changed' })
}
</script>

<template>
  <section>
    <h1>Set a new password</h1>
    <template v-if="isChanged">
      <p role="status">
        Your password is changed, and you are logged out everywhere.
      </p>
      <NuxtLink to="/login">
        Log in
      </NuxtLink>
    </template>
    <template v-else-if="!link || fieldErrors.token">
      <p role="alert">
        {{ fieldErrors.token?.join(' ') ?? 'This link is not complete. Open it from the email again, or ask for a new one.' }}
      </p>
      <NuxtLink to="/forgot-password">
        Ask for a new link
      </NuxtLink>
    </template>
    <AccountForm
      v-else
      submit-label="Set password"
      pending-label="Saving…"
      :is-pending="isPending"
      :request-error="requestError"
      @submit="submit"
    >
      <p>For {{ link.email }}</p>
      <FormField
        v-model="form.password"
        name="password"
        label="New password"
        type="password"
        required
        :maxlength="255"
        autocomplete="new-password"
        hint="At least 10 characters"
        :errors="fieldErrors.password"
      />
      <FormField
        v-model="form.password_confirmation"
        name="password_confirmation"
        label="New password again"
        type="password"
        required
        :maxlength="255"
        autocomplete="new-password"
        :errors="fieldErrors.password_confirmation"
      />
    </AccountForm>
  </section>
</template>

<style scoped>
p {
  overflow-wrap: anywhere;
}
</style>
