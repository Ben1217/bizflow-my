<script setup lang="ts">
import type { Invoice, InvoicePayment } from '~/composables/useInvoiceForm'

const { invoice } = defineProps<{ invoice: Invoice }>()
const emit = defineEmits<{ updated: [invoice: Invoice] }>()

const heading = useTemplateRef('heading')
const isRecording = ref(false)
const paymentToVoid = shallowRef<InvoicePayment>()
const message = ref('')

// Kept until a payment is recorded, so that trying again after a lost connection cannot record it twice.
const paymentKey = ref(crypto.randomUUID())

// Nobody has to pay a cancelled invoice, but money that was received for it still shows.
const isCancelled = computed(() => invoice.status === 'cancelled')
const canRecord = computed(() => !isCancelled.value && !invoice.cancellation?.requested_at && Number(invoice.balance) > 0)
const isRefundDue = computed(() => !isCancelled.value && Number(invoice.refund_due ?? 0) > 0)

const summary = computed(() => [
  { label: 'Payment status', value: invoice.payment_status && paymentStatusLabel(invoice.payment_status), isShown: !isCancelled.value },
  { label: 'Amount debited', value: `RM ${formatMoney(invoice.amount_debited ?? '')}`, isShown: Number(invoice.amount_debited ?? 0) > 0 },
  { label: 'Amount credited', value: `RM ${formatMoney(invoice.amount_credited ?? '')}`, isShown: Number(invoice.amount_credited ?? 0) > 0 },
  { label: 'Amount paid', value: `RM ${formatMoney(invoice.amount_paid ?? '')}`, isShown: true },
  { label: 'Balance', value: `RM ${formatMoney(invoice.balance ?? '')}`, isShown: !isCancelled.value },
  { label: 'Refund due', value: `RM ${formatMoney(invoice.refund_due ?? '')}`, isShown: isRefundDue.value },
].filter(({ isShown }) => isShown))

function nameOf(payment: InvoicePayment) {
  return `the payment of RM ${formatMoney(payment.amount)} on ${formatDate(payment.paid_on)}`
}

async function show(changed: Invoice, text: string) {
  emit('updated', changed)
  message.value = text
  // The button that opened the dialog may be gone, and the browser would lose the focus with it.
  await nextTick()
  heading.value?.focus()
}

function onRecorded(changed: Invoice) {
  paymentKey.value = crypto.randomUUID()
  return show(changed, 'The payment was recorded.')
}
</script>

<template>
  <section aria-labelledby="payments-heading">
    <h2
      id="payments-heading"
      ref="heading"
      tabindex="-1"
    >
      Payments
    </h2>
    <p role="status">
      {{ message }}
    </p>
    <dl>
      <div
        v-for="{ label, value } in summary"
        :key="label"
      >
        <dt>{{ label }}</dt>
        <dd>{{ value }}</dd>
      </div>
    </dl>
    <p v-if="isRefundDue">
      The customer paid more than is owed now. This app does not record refunds yet.
    </p>
    <button
      v-if="canRecord"
      type="button"
      @click="isRecording = true"
    >
      Record payment
    </button>

    <p v-if="!invoice.payments?.length">
      No payments are recorded yet.
    </p>
    <!-- Can get the focus, so that the arrow keys can scroll it on a small screen. -->
    <div
      v-else
      class="table-frame"
      role="region"
      aria-labelledby="payments-heading"
      tabindex="0"
    >
      <table>
        <thead>
          <tr>
            <th scope="col">
              Date
            </th>
            <th
              scope="col"
              class="number"
            >
              Amount (RM)
            </th>
            <th scope="col">
              Method
            </th>
            <th scope="col">
              Reference
            </th>
            <th scope="col">
              State
            </th>
            <th scope="col">
              Actions
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="payment in invoice.payments"
            :key="payment.id"
            :class="{ voided: payment.voided_at }"
          >
            <td class="amount">
              {{ formatDate(payment.paid_on) }}
            </td>
            <td class="amount number">
              {{ formatMoney(payment.amount) }}
            </td>
            <td>{{ paymentMethodLabel(payment.method) }}</td>
            <td>{{ payment.reference ?? '–' }}</td>
            <td>{{ payment.voided_at ? 'Voided' : 'Counted' }}</td>
            <td>
              <button
                v-if="!payment.voided_at"
                type="button"
                :aria-label="`Void ${nameOf(payment)}`"
                @click="paymentToVoid = payment"
              >
                Void
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <RecordPaymentDialog
      v-if="isRecording"
      :invoice="invoice"
      :payment-key="paymentKey"
      @recorded="onRecorded"
      @close="isRecording = false"
    />
    <VoidPaymentDialog
      v-if="paymentToVoid"
      :invoice-id="invoice.id"
      :payment="paymentToVoid"
      @voided="changed => show(changed, 'The payment was voided.')"
      @close="paymentToVoid = undefined"
    />
  </section>
</template>

<style scoped src="~/assets/list-page.css"></style>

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
}

.table-frame {
  margin-top: 1rem;
}

.number {
  text-align: right;
}

/* The State column says it too, so the line is not the only sign. */
.voided .number {
  text-decoration: line-through;
}
</style>
