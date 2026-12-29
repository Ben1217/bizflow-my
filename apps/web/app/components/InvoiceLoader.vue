<script setup lang="ts">
import type { Invoice } from '~/composables/useInvoiceForm'

// Without an ID the editor starts a new invoice.
const { id } = defineProps<{ id: string | null }>()
const emit = defineEmits<{ created: [id: string], issued: [number: string | null] }>()

const HTTP_NOT_FOUND = 404

const { data, error, refresh } = useFetch<{ data: Invoice }>(
  `${useCompanyPaths().api}/invoices/${encodeURIComponent(id ?? 'new')}`,
  { immediate: id !== null },
)
const { data: taxRates, error: taxRatesError, refresh: reloadTaxRates } = useAllTaxRates()

// Issued in the editor just now, or found to be issued by someone else.
const justIssued = shallowRef<Invoice>()
// After a payment or another change, and while the page refreshes itself.
const updated = shallowRef<Invoice>()
const issued = computed(() => updated.value ?? justIssued.value ?? (data.value?.data.status === 'draft' ? undefined : data.value?.data))

const isCorrecting = ref(false)
// The form that had the focus is gone.
const wasCorrecting = ref(false)
const notice = ref('')

function show(invoice: Invoice, text = '') {
  updated.value = invoice
  notice.value = text
}

function startCorrection() {
  isCorrecting.value = true
  notice.value = ''
}

function endCorrection() {
  isCorrecting.value = false
  wasCorrecting.value = true
}

function endCorrectionWith(invoice: Invoice, text = '') {
  show(invoice, text)
  endCorrection()
}

const { startFast } = useInvoiceRefresh(issued, show)
watch(issued, invoice => invoice && emit('issued', invoice.number), { immediate: true })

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
  <IssuedInvoice
    v-if="issued && !isCorrecting"
    :invoice="issued"
    :takes-focus="justIssued !== undefined || wasCorrecting"
    :notice="notice"
    @updated="show"
    @sent="startFast"
    @correct="startCorrection"
  />
  <p v-else-if="error?.status === HTTP_NOT_FOUND">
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
    v-else-if="!taxRates || (id && !data && !issued)"
    aria-live="polite"
  >
    Loading…
  </p>
  <InvoiceCorrection
    v-else-if="issued"
    :invoice="issued"
    :tax-rates="taxRates"
    @corrected="invoice => endCorrectionWith(invoice, 'The invoice is corrected and is being sent to LHDN.')"
    @loaded="endCorrectionWith"
    @close="endCorrection"
  />
  <InvoiceEditor
    v-else
    :initial="data?.data ?? null"
    :tax-rates="taxRates"
    @created="newId => emit('created', newId)"
    @issued="invoice => justIssued = invoice"
  />
</template>

<style scoped>
button {
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}
</style>
