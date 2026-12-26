<script setup lang="ts">
import type { Invoice } from '~/composables/useInvoiceForm'

// Show it with v-if, so that it opens at once and starts with the latest balance every time.
const { invoice, paymentKey } = defineProps<{
  invoice: Invoice
  // The same for every attempt, so that the server records the payment only once.
  paymentKey: string
}>()
const emit = defineEmits<{ recorded: [invoice: Invoice], close: [] }>()

// The server refuses older dates too, because they are typing mistakes, such as the year 0026.
const FIRST_DATE = '2000-01-01'

const paths = useCompanyPaths()
const { fieldErrors, requestError, isPending, request } = useRecordRequests('payment')
const dialog = useTemplateRef('dialog')

const form = reactive({
  amount: invoice.balance ?? '',
  paid_on: todayInMalaysia(),
  method: null as string | null,
  reference: null as string | null,
})

async function save() {
  // A double click arrives before the button is disabled.
  if (isPending.value) {
    return
  }
  const response = await request<{ data: Invoice }>(
    `${paths.api}/invoices/${encodeURIComponent(invoice.id)}/payments`,
    'POST',
    { ...form, reference: form.reference || null },
    { action: 'recorded', headers: { 'Idempotency-Key': paymentKey } },
  )

  if (response?.body) {
    closeDialog()
    emit('recorded', response.body.data)
  }
}

// Closing it first lets the browser return the focus to the button that opened it.
function closeDialog() {
  dialog.value?.close()
}

function keepOpenWhileSaving(event: Event) {
  if (isPending.value) {
    event.preventDefault()
  }
}

// Pressing Esc twice closes it even so. It then opens again, or the answer of the server would never be shown.
function onClose() {
  if (isPending.value) {
    dialog.value?.showModal()
    return
  }
  emit('close')
}

onMounted(() => dialog.value?.showModal())
</script>

<template>
  <dialog
    ref="dialog"
    aria-labelledby="payment-dialog-title"
    @cancel="keepOpenWhileSaving"
    @close="onClose"
  >
    <h2 id="payment-dialog-title">
      Record a payment for {{ invoice.number }}
    </h2>
    <p>Left to pay: RM {{ formatMoney(invoice.balance ?? '') }}</p>
    <RecordForm
      :is-pending="isPending"
      :request-error="requestError"
      @submit="save"
      @cancel="closeDialog"
    >
      <FormField
        v-model="form.amount"
        name="amount"
        label="Amount (RM)"
        inputmode="decimal"
        required
        :errors="fieldErrors.amount"
      />
      <FormField
        v-model="form.paid_on"
        name="paid_on"
        label="Payment date"
        type="date"
        required
        :min="FIRST_DATE"
        :errors="fieldErrors.paid_on"
      />
      <FormField
        v-model="form.method"
        name="method"
        label="Payment method"
        type="select"
        required
        :options="paymentMethods"
        :errors="fieldErrors.method"
      />
      <FormField
        v-model="form.reference"
        name="reference"
        label="Reference"
        hint="For example the number of the transfer or cheque"
        :maxlength="100"
        :errors="fieldErrors.reference"
      />
    </RecordForm>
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
</style>
