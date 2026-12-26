<script setup lang="ts">
import type { Invoice } from '~/composables/useInvoiceForm'

const { invoice, takesFocus } = defineProps<{
  invoice: Invoice
  // When it replaces the editor, whose focused button is gone.
  takesFocus: boolean
}>()

const section = useTemplateRef('section')

const details = computed(() => [
  { label: 'Status', value: invoiceStatusLabel(invoice.status) },
  { label: 'Customer', value: invoice.customer_name },
  { label: 'Issue date', value: invoice.issue_date && formatDate(invoice.issue_date) },
  { label: 'Due date', value: invoice.due_date && formatDate(invoice.due_date) },
])

onMounted(() => {
  if (takesFocus) {
    section.value?.focus()
  }
})
</script>

<template>
  <div
    ref="section"
    tabindex="-1"
  >
    <p>This invoice is issued, so it can no longer be changed.</p>
    <dl>
      <div
        v-for="{ label, value } in details"
        :key="label"
      >
        <dt>{{ label }}</dt>
        <dd>{{ value || '–' }}</dd>
      </div>
    </dl>
    <InvoiceTotals
      :totals="invoice"
      :shows-rounding="invoice.round_to_five_sen"
    />
  </div>
</template>

<style scoped>
dl {
  max-width: 24rem;
}

dl > div {
  display: flex;
  gap: 1rem;
  justify-content: space-between;
  padding: 0.25rem 0;
}

dd {
  margin: 0;
  text-align: right;
  overflow-wrap: anywhere;
}
</style>
