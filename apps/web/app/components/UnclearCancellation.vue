<script setup lang="ts">
// LHDN gave no clear answer to a request to cancel, and only the user can find out what came of it.
const { subject, requestedAt, until, isTooLate } = defineProps<{
  subject: 'invoice' | 'note'
  requestedAt: string
  // The end of the 72 hours, when it is known.
  until: string | null
  isTooLate: boolean
  // What is needed when it is still valid after that.
  remedy: string
}>()

const deadline = computed(() => until
  ? `before ${formatDateTime(until)}`
  : 'within 72 hours after LHDN found it valid')
</script>

<template>
  <p>
    The app asked LHDN on {{ formatDateTime(requestedAt) }} to cancel this {{ subject }}, but got no clear answer.
    <strong>The app does not check this by itself.</strong> Wait 2 minutes, then use “Check with LHDN”.
    <template v-if="isTooLate">
      LHDN allowed cancelling until {{ formatDateTime(until ?? '') }}, so if this {{ subject }} is still valid, {{ remedy }} instead.
    </template>
    <template v-else>
      If it is still valid, cancel it again {{ deadline }}.
    </template>
  </p>
</template>
