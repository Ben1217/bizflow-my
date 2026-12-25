<script setup lang="ts">
import type { Invoice } from '~/composables/useInvoiceForm'

// Without an ID the editor starts a new invoice.
const { id } = defineProps<{ id: string | null }>()
const emit = defineEmits<{ created: [id: string] }>()

const HTTP_NOT_FOUND = 404

const { data, error, refresh } = useFetch<{ data: Invoice }>(
  `${useCompanyPaths().api}/invoices/${encodeURIComponent(id ?? 'new')}`,
  { immediate: id !== null },
)
const { data: taxRates, error: taxRatesError, refresh: reloadTaxRates } = useAllTaxRates()

function retry() {
  if (error.value) {
    refresh()
  }
  if (taxRatesError.value) {
    reloadTaxRates()
  }
}
</script>

<template>
  <p v-if="error?.status === HTTP_NOT_FOUND">
    Invoice not found.
  </p>
  <div v-else-if="error || taxRatesError">
    <p role="alert">
      The invoice could not be loaded.
    </p>
    <button
      type="button"
      @click="retry"
    >
      Try again
    </button>
  </div>
  <p
    v-else-if="!taxRates || (id && !data)"
    aria-live="polite"
  >
    Loading…
  </p>
  <InvoiceEditor
    v-else
    :initial="data?.data ?? null"
    :tax-rates="taxRates"
    @created="newId => emit('created', newId)"
  />
</template>

<style scoped>
button {
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}
</style>
