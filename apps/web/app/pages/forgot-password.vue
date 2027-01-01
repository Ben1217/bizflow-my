<script setup lang="ts">
definePageMeta({ layout: 'account' })
useSeoMeta({ title: 'Forgot password - InvoiceDesk' })

const { fieldErrors, requestError, isPending, send } = useRecordRequests('link')
const email = ref('')
const isSent = ref(false)

async function submit() {
  isSent.value = await send('/api/auth/forgot-password', 'POST', { email: email.value }, { action: 'sent' })
}
</script>

<template>
  <section>
    <h1>Forgot your password?</h1>
    <p
      v-if="isSent"
      role="status"
    >
      If {{ email }} has an account, a link to set a new password is on its way. It works for one hour. Look in your spam folder
      too.
    </p>
    <template v-else>
      <p>Enter your email, and we send you a link to set a new one.</p>
      <AccountForm
        submit-label="Send the link"
        pending-label="Sending…"
        :is-pending="isPending"
        :request-error="requestError"
        @submit="submit"
      >
        <FormField
          v-model="email"
          name="email"
          label="Email"
          type="email"
          required
          :maxlength="255"
          autocomplete="username"
          :errors="fieldErrors.email"
        />
      </AccountForm>
    </template>
    <NuxtLink to="/login">
      Back to log in
    </NuxtLink>
  </section>
</template>

<style scoped>
p {
  overflow-wrap: anywhere;
}
</style>
