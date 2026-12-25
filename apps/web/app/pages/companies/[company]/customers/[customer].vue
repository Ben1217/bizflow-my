<script setup lang="ts">
import type { CustomerFields } from '~/components/CustomerForm.vue'

const HTTP_NOT_FOUND = 404

const paths = useCompanyPaths()
const id = String(useRoute().params.customer)
const { data, error, refresh } = useFetch<{ data: CustomerFields }>(
  `${paths.api}/customers/${encodeURIComponent(id)}`,
)

useSeoMeta({ title: 'Edit customer - InvoiceDesk' })
</script>

<template>
  <section>
    <h1>Edit customer</h1>
    <p v-if="error?.status === HTTP_NOT_FOUND">
      Customer not found.
    </p>
    <div v-else-if="error">
      <p role="alert">
        The customer could not be loaded.
      </p>
      <button
        type="button"
        @click="refresh()"
      >
        Try again
      </button>
    </div>
    <p
      v-else-if="!data"
      aria-live="polite"
    >
      Loading…
    </p>
    <CustomerForm
      v-else
      :id="id"
      :initial="data.data"
    />
  </section>
</template>

<style scoped>
button {
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}
</style>
