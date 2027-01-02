<script setup lang="ts">
// The start page after the login. It only leads on to the dashboard of the current company.
const { data, error, refresh } = useCurrentUser()

// Until a user can switch companies, the first membership is the current company.
watch(() => data.value?.data.companies[0], (company) => {
  if (company) {
    navigateTo(`/companies/${company.id}`, { replace: true })
  }
}, { immediate: true })

useSeoMeta({ title: 'InvoiceDesk' })
</script>

<template>
  <section>
    <h1>InvoiceDesk</h1>
    <div v-if="error">
      <p role="alert">
        Your companies could not be loaded.
      </p>
      <button
        type="button"
        @click="refresh()"
      >
        Try again
      </button>
    </div>
    <p
      v-else-if="data && data.data.companies.length === 0"
      aria-live="polite"
    >
      You do not belong to a company yet.
    </p>
    <p
      v-else
      aria-live="polite"
    >
      Loading…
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
