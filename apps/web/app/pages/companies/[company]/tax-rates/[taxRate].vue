<script setup lang="ts">
import type { TaxRateFields } from '~/components/TaxRateForm.vue'

const HTTP_NOT_FOUND = 404

const paths = useCompanyPaths()
const id = String(useRoute().params.taxRate)
const { data, error, refresh } = useFetch<{ data: TaxRateFields }>(
  `${paths.api}/tax-rates/${encodeURIComponent(id)}`,
)

useSeoMeta({ title: 'Edit tax rate - InvoiceDesk' })
</script>

<template>
  <section>
    <h1>Edit tax rate</h1>
    <p v-if="error?.status === HTTP_NOT_FOUND">
      Tax rate not found.
    </p>
    <div v-else-if="error">
      <p role="alert">
        The tax rate could not be loaded.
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
    <TaxRateForm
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
