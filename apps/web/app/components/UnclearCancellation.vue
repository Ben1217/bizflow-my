<script setup lang="ts">
import type { CancelOutcome } from '~/composables/useInvoiceForm'

// LHDN gave no clear answer to a request to cancel. The app asks again by itself until a day after the deadline.
const { subject, requestedAt, until, isTooLate, outcome = null } = defineProps<{
  subject: 'invoice' | 'note'
  requestedAt: string
  // The end of the 72 hours, when it is known.
  until: string | null
  isTooLate: boolean
  // What to do when it is still valid after that.
  remedy: string
  outcome?: CancelOutcome | null
}>()

const deadline = computed(() => until
  ? `before ${formatDateTime(until)}`
  : 'within 72 hours after LHDN found it valid')
</script>

<template>
  <p>
    The app asked LHDN on {{ formatDateTime(requestedAt) }} to cancel this {{ subject }}, but got no clear answer.
    <template v-if="outcome?.type === 'cancel_check_stopped'">
      <strong>The app stopped checking on {{ formatDateTime(outcome.at) }}.</strong> Use “Check with LHDN” to find out.
    </template>
    <template v-else>
      The app goes on checking by itself. You can also use “Check with LHDN”, from 2 minutes after the request.
    </template>
    <template v-if="isTooLate">
      LHDN allowed cancelling until {{ formatDateTime(until ?? '') }}, so if this {{ subject }} is still valid, {{ remedy }}.
    </template>
    <template v-else>
      If it is still valid, cancel it again {{ deadline }}.
    </template>
  </p>
</template>
