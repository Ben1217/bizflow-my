<script setup lang="ts">
import type { Invoice, InvoiceCancellation, ListedNote } from '~/composables/useInvoiceForm'

const { invoice, cancellation } = defineProps<{ invoice: Invoice, cancellation: InvoiceCancellation }>()
const emit = defineEmits<{ updated: [invoice: Invoice] }>()

const heading = useTemplateRef('heading')
const isCancelling = ref(false)
const message = ref('')

const hasPayments = computed(() => invoice.payments?.some(({ voided_at }) => !voided_at) ?? false)
const isValid = computed(() => invoice.status === 'valid')
const hasResult = computed(() => isValid.value || ['invalid', 'rejected'].includes(invoice.status))
const numbersOf = (notes: ListedNote[] = []) => notes.filter(({ status }) => status !== 'cancelled').map(({ number }) => number)
const activeCredits = computed(() => numbersOf(invoice.credit_notes))
const activeDebits = computed(() => numbersOf(invoice.debit_notes))
const activeNotes = computed(() => [...activeCredits.value, ...activeDebits.value])
const activeKinds = computed(() => {
  if (activeCredits.value.length > 0 && activeDebits.value.length > 0) {
    return 'credit and debit notes'
  }
  const kind = activeDebits.value.length > 0 ? 'debit' : 'credit'
  return activeNotes.value.length === 1 ? `a ${kind} note` : `${kind} notes`
})
const canCancel = computed(() => hasResult.value && !cancellation.is_too_late && !hasPayments.value && activeNotes.value.length === 0)

const explanation = computed(() => {
  if (!hasResult.value) {
    return 'This invoice cannot be cancelled yet, because LHDN may be receiving or checking it.'
  }
  if (cancellation.is_too_late) {
    return `LHDN allowed cancelling this invoice until ${formatDateTime(cancellation.until ?? '')}. Now it needs a credit note instead.`
  }
  if (hasPayments.value) {
    return 'This invoice has payments. Void them first, and then you can cancel it.'
  }
  if (activeNotes.value.length > 0) {
    return `This invoice has ${activeKinds.value}. Cancel ${activeNotes.value.join(', ')} first, and then you can cancel the invoice.`
  }
  if (!isValid.value) {
    return 'LHDN has no valid copy of this invoice, so it is cancelled only in this app.'
  }
  return cancellation.until
    ? `LHDN allows cancelling this invoice until ${formatDateTime(cancellation.until)}.`
    : 'LHDN allows cancelling only for 72 hours after it found the invoice valid.'
})

async function onCancelled(changed: Invoice) {
  emit('updated', changed)
  message.value = 'The invoice was cancelled.'
  // The button that opened the dialog is gone, and the browser would lose the focus with it.
  await nextTick()
  heading.value?.focus()
}
</script>

<template>
  <section aria-labelledby="cancellation-heading">
    <h2
      id="cancellation-heading"
      ref="heading"
      tabindex="-1"
    >
      Cancellation
    </h2>
    <p role="status">
      {{ message }}
    </p>

    <template v-if="cancellation.cancelled_at">
      <p>This invoice was cancelled on {{ formatDateTime(cancellation.cancelled_at) }}.</p>
      <p
        v-if="cancellation.reason"
        class="reason"
      >
        Reason: {{ cancellation.reason }}
      </p>
      <p>Its products are back in the stock. To bill the customer again, duplicate it and correct the copy.</p>
      <p v-if="hasPayments">
        It still has payments. If you gave the money back, void them.
      </p>
    </template>
    <template v-else>
      <UnclearCancellation
        v-if="cancellation.requested_at"
        subject="invoice"
        :requested-at="cancellation.requested_at"
        :until="cancellation.until"
        :is-too-late="cancellation.is_too_late"
        remedy="it needs a credit note instead"
        :outcome="invoice.cancel_outcome"
      />
      <p v-else-if="invoice.cancel_outcome?.type === 'not_cancelled'">
        LHDN did not cancel this invoice. A check on {{ formatDateTime(invoice.cancel_outcome.at) }} found that it is still valid.
      </p>
      <!-- Not after the deadline of an unclear cancellation, because the invoice may be cancelled and then needs nothing. -->
      <p v-if="!cancellation.requested_at || !cancellation.is_too_late">
        {{ explanation }}
      </p>
      <button
        v-if="canCancel"
        type="button"
        @click="isCancelling = true"
      >
        Cancel invoice
      </button>
    </template>

    <CancelInvoiceDialog
      v-if="isCancelling"
      :invoice="invoice"
      @cancelled="onCancelled"
      @reloaded="changed => emit('updated', changed)"
      @close="isCancelling = false"
    />
  </section>
</template>

<style scoped src="~/assets/list-page.css"></style>

<style scoped>
/* Keeps the line breaks that the user typed. */
.reason {
  white-space: pre-line;
  overflow-wrap: anywhere;
}
</style>
