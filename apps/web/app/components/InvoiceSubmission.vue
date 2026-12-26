<script setup lang="ts">
import type { Invoice, InvoiceSubmission } from '~/composables/useInvoiceForm'

const { invoice, submission } = defineProps<{ invoice: Invoice, submission: InvoiceSubmission }>()
const emit = defineEmits<{ updated: [invoice: Invoice] }>()

const paths = useCompanyPaths()
const invoiceUrl = `${paths.api}/invoices/${encodeURIComponent(invoice.id)}`
const { requestError, isPending, request } = useRecordRequests('invoice')
const heading = useTemplateRef('heading')
const message = ref('')
const isChecking = ref(false)

const waitingText = computed(() => {
  switch (submission.problem) {
    case 'login_refused':
      return 'Not sent: LHDN refused the login details of this company. Replace them, and then send the invoice.'
    case 'unavailable':
      return submission.retry_at
        ? `LHDN could not be reached. The app tries again by itself at ${formatDateTime(submission.retry_at)}.`
        : 'LHDN could not be reached for a day, so the app stopped trying.'
    case 'unexpected':
      return 'Not sent, because something went wrong in this app. Try to send it again.'
    default:
      return 'LHDN has not received this invoice yet.'
  }
})

const reconciliationText = computed(() => {
  if (submission.problem === 'not_found') {
    return 'The app sent this invoice without a clear answer. A later search shows that LHDN does not have this invoice.'
  }
  const next = submission.retry_at ? ` The app looks for it again at ${formatDateTime(submission.retry_at)}.` : ''
  return `The app sent this invoice, but could not find out whether LHDN received it.${next}`
})

async function show(changed: Invoice, text: string) {
  emit('updated', changed)
  message.value = text
  // The button that was used may be gone, and the browser would lose the focus with it.
  await nextTick()
  heading.value?.focus()
}

async function send() {
  message.value = ''
  const response = await request<{ data: Invoice }>(`${invoiceUrl}/send`, 'POST', undefined, { action: 'sent' })
  if (response?.body) {
    const { data } = response.body
    await show(data, data.status === 'queued' ? 'The invoice is being sent. Check the status in a moment.' : '')
  }
}

async function check() {
  isChecking.value = true
  message.value = ''
  requestError.value = ''
  try {
    const { data } = await $fetch<{ data: Invoice }>(invoiceUrl)
    await show(data, data.status === invoice.status ? 'The status has not changed.' : 'The status has changed.')
  }
  catch {
    requestError.value = 'The status could not be loaded. Try again.'
  }
  finally {
    isChecking.value = false
  }
}
</script>

<template>
  <section aria-labelledby="lhdn-heading">
    <h2
      id="lhdn-heading"
      ref="heading"
      tabindex="-1"
    >
      LHDN MyInvois
    </h2>
    <p role="status">
      {{ message }}
    </p>
    <p
      v-if="requestError"
      role="alert"
      class="request-error"
    >
      {{ requestError }}
    </p>

    <template v-if="invoice.status === 'submitted'">
      <p v-if="submission.submitted_at">
        LHDN received this invoice on {{ formatDateTime(submission.submitted_at) }}. That does not mean yet that it is valid.
      </p>
      <p class="document-id">
        LHDN document ID: {{ submission.uuid }}
      </p>
    </template>
    <template v-else>
      <template v-if="invoice.status === 'rejected'">
        <p>LHDN rejected this invoice:</p>
        <ul class="errors">
          <li
            v-for="(error, index) in submission.errors"
            :key="index"
          >
            {{ error.message }}<template v-if="error.code">
              ({{ error.code }})
            </template>
          </li>
        </ul>
      </template>
      <template v-else-if="invoice.status === 'needs_reconciliation'">
        <p>{{ reconciliationText }}</p>
        <p>
          To avoid a duplicate, the app does not send it again by itself. The button below searches first, and sends the
          invoice only if LHDN does not have it.
        </p>
      </template>
      <p v-else-if="submission.is_connected">
        {{ waitingText }}
      </p>

      <p v-if="!submission.is_connected">
        This company is not connected to MyInvois, so the invoice cannot be sent.
      </p>
      <NuxtLink
        v-if="!submission.is_connected || submission.problem === 'login_refused'"
        :to="`${paths.page}/myinvois`"
        class="link"
      >
        MyInvois connection
      </NuxtLink>
      <div
        v-if="submission.is_connected"
        class="actions"
      >
        <button
          type="button"
          :disabled="isPending || isChecking"
          @click="send"
        >
          {{ invoice.status === 'needs_reconciliation' ? 'Search and send to LHDN' : 'Send to LHDN' }}
        </button>
        <button
          v-if="invoice.status !== 'rejected'"
          type="button"
          :disabled="isPending || isChecking"
          @click="check"
        >
          Check status
        </button>
      </div>
    </template>
  </section>
</template>

<style scoped src="~/assets/list-page.css"></style>

<style scoped>
.actions {
  flex-wrap: wrap;
}

.document-id,
.errors {
  overflow-wrap: anywhere;
}
</style>
