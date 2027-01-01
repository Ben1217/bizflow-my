<script setup lang="ts">
// A page and not only a button, because the way here asks about changes that are not saved before anything is logged out.
definePageMeta({ layout: 'account' })
useSeoMeta({ title: 'Log out - InvoiceDesk' })

const HTTP_UNAUTHORIZED = 401
const hasFailed = ref(false)
// A link on another website can open this page too. It must not log anyone out, so then the user has to confirm.
const isAsked = ref(Boolean(window.history.state?.back))

async function logOut() {
  isAsked.value = true
  hasFailed.value = false
  try {
    await $fetch('/api/auth/logout', { method: 'POST' })
  }
  catch (error) {
    // Already logged out is fine too.
    if ((error as { status?: number }).status !== HTTP_UNAUTHORIZED) {
      hasFailed.value = true
      return
    }
  }
  // Loads the whole app again, so nothing of this user stays in the memory of the page.
  await navigateTo('/login', { external: true, replace: true })
}

onMounted(() => isAsked.value && logOut())
</script>

<template>
  <section>
    <h1>Log out</h1>
    <button
      v-if="!isAsked"
      type="button"
      @click="logOut"
    >
      Log out
    </button>
    <template v-else-if="hasFailed">
      <p role="alert">
        You are still logged in, because the server did not answer. Check your connection and try again.
      </p>
      <button
        type="button"
        @click="logOut"
      >
        Try again
      </button>
    </template>
    <p
      v-else
      role="status"
    >
      Logging out…
    </p>
  </section>
</template>

<style scoped>
button {
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}
</style>
