<script setup lang="ts">
import type { Invoice, InvoicePayment } from '~/composables/useInvoiceForm'

// Show it with v-if, so that it opens at once.
const { invoiceId, payment } = defineProps<{ invoiceId: string, payment: InvoicePayment }>()
const emit = defineEmits<{ voided: [invoice: Invoice], close: [] }>()

const paths = useCompanyPaths()
const { requestError, isPending, request } = useRecordRequests('payment')
const dialog = useTemplateRef('dialog')

async function voidPayment() {
  // The button is not really disabled meanwhile, because the browser would take the focus away.
  if (isPending.value) {
    return
  }
  const response = await request<{ data: Invoice }>(
    `${paths.api}/invoices/${encodeURIComponent(invoiceId)}/payments/${encodeURIComponent(payment.id)}/void`,
    'POST',
    undefined,
    { action: 'voided' },
  )

  if (response?.body) {
    dialog.value?.close()
    emit('voided', response.body.data)
  }
}

function keepOpenWhileVoiding(event: Event) {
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
    aria-labelledby="void-title"
    aria-describedby="void-message"
    @cancel="keepOpenWhileVoiding"
    @close="onClose"
  >
    <h2 id="void-title">
      Void this payment?
    </h2>
    <p id="void-message">
      The payment of RM {{ formatMoney(payment.amount) }} on {{ formatDate(payment.paid_on) }} will no longer count, and
      its amount is added to the balance again. It stays in the list as voided. This cannot be undone.
    </p>
    <p
      v-if="requestError"
      role="alert"
      class="error"
    >
      {{ requestError }}
    </p>
    <div class="actions">
      <button
        type="button"
        :aria-disabled="isPending"
        @click="voidPayment"
      >
        {{ isPending ? 'Voiding…' : 'Void payment' }}
      </button>
      <button
        type="button"
        :disabled="isPending"
        @click="dialog?.close()"
      >
        Cancel
      </button>
    </div>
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

.error {
  color: #b91c1c;
}

.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 1rem;
}

button {
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}

[aria-disabled='true'] {
  color: #6b7280;
  cursor: default;
}
</style>
