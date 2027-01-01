<script setup lang="ts">
import type { InvoiceEvent } from '~/composables/useInvoiceForm'

const { events } = defineProps<{ events: InvoiceEvent[] }>()

function textOf(event: InvoiceEvent) {
  switch (event.type) {
    case 'issued':
      return 'Issued'
    case 'sent':
      return (event.attempts ?? 1) > 1
        ? `Sent to LHDN, ${event.attempts} attempts, last at ${formatLaterTime(event.last_at ?? event.at, event.at)}`
        : 'Sent to LHDN'
    case 'send_requested':
      return 'Asked to send again'
    case 'corrected':
      return 'Corrected'
    case 'cancel_requested':
      return 'Asked to cancel'
    case 'cancel_not_sent':
      return 'Not sent: the app could not ask LHDN'
    case 'not_cancelled':
      return 'Not cancelled: still valid at LHDN'
    case 'cancel_check_stopped':
      return 'Stopped checking: LHDN gave no clear answer'
    case 'payment_recorded':
      return `Payment of RM ${formatMoney(event.amount ?? '')} recorded`
    case 'payment_voided':
      return `Payment of RM ${formatMoney(event.amount ?? '')} voided`
    default:
      return invoiceStatusLabel(event.type)
  }
}
</script>

<template>
  <section aria-labelledby="history-heading">
    <h2 id="history-heading">
      History
    </h2>
    <p>Times are in Malaysian time.</p>
    <ol>
      <li
        v-for="(event, index) in events"
        :key="index"
      >
        <time :datetime="event.at">{{ formatDateTime(event.at) }}</time>
        <span>
          {{ textOf(event) }}
          <template v-if="event.by">by {{ event.by }}</template>
        </span>
      </li>
    </ol>
  </section>
</template>

<style scoped>
ol {
  margin: 0;
  padding: 0;
  list-style: none;
}

li {
  display: grid;
  gap: 0 1rem;
  padding: 0.5rem 0;
  border-bottom: 1px solid #d1d5db;
  overflow-wrap: anywhere;
}

time {
  color: #4b5563;
}

@media (min-width: 768px) {
  li {
    grid-template-columns: 13rem 1fr;
  }
}
</style>
