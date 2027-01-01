<script setup lang="ts">
// Lies on top of the page, so that changes which are not saved are still there after the login.
const { email } = defineProps<{ email: string }>()

const isExpired = useSessionExpired()
const { fieldErrors, requestError, isPending, logIn } = useLogin()
const password = ref('')
const dialog = useTemplateRef('dialog')

// Pressing Esc twice closes it even so. Nothing on the page works without a login, so it opens again.
function onClose() {
  if (isExpired.value) {
    dialog.value?.showModal()
  }
}

onMounted(() => dialog.value?.showModal())
</script>

<template>
  <dialog
    ref="dialog"
    aria-labelledby="expired-title"
    aria-describedby="expired-message"
    @cancel.prevent
    @close="onClose"
  >
    <h2 id="expired-title">
      Log in again
    </h2>
    <p id="expired-message">
      You were logged out. Enter the password of {{ email }} to go on. What you typed on this page is still here, and you may
      have to save it again.
    </p>
    <AccountForm
      submit-label="Log in"
      pending-label="Logging in…"
      :is-pending="isPending"
      :request-error="requestError"
      @submit="logIn(email, password)"
    >
      <FormField
        v-model="password"
        name="expired-password"
        label="Password"
        type="password"
        required
        autocomplete="current-password"
        :errors="fieldErrors.password ?? fieldErrors.email"
      />
    </AccountForm>
    <!-- Loads the whole app again, so nothing of this user stays on the page. -->
    <a
      href="/login"
      class="other-account"
    >Use another account</a>
  </dialog>
</template>

<style scoped>
dialog {
  box-sizing: border-box;
  width: min(32rem, calc(100vw - 2rem));
  padding: 1.5rem;
  border: 1px solid #6b7280;
  border-radius: 0.5rem;
  color: inherit;
}

dialog::backdrop {
  background: rgb(0 0 0 / 50%);
}

h2 {
  margin-top: 0;
}

#expired-message {
  overflow-wrap: anywhere;
}

.other-account {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  margin-top: 0.5rem;
  color: #1d4ed8;
}
</style>
