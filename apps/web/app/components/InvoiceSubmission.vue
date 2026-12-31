<script setup lang="ts" generic="AnyDocument extends Invoice | Note">
import type { Invoice, InvoiceSubmission } from '~/composables/useInvoiceForm'
import type { DocumentNoun, Note } from '~/composables/useNote'

const { noun, invoice, submission } = defineProps<{
  noun: DocumentNoun
  // Or a credit or debit note, see the noun.
  invoice: AnyDocument
  submission: InvoiceSubmission
}>()
const emit = defineEmits<{ updated: [invoice: AnyDocument], sent: [] }>()

const paths = useCompanyPaths()
const invoiceUrl = `${paths.api}/${documentFolder(noun)}/${encodeURIComponent(invoice.id)}`
const { requestError, isPending, isDelayed, request } = useRecordRequests(noun)
const heading = useTemplateRef('heading')
const message = ref('')
const isChecking = ref(false)
// While this section shows an answer that the user asked for, and says so itself.
let isShowing = false

const attentionText = computed(() => {
  switch (submission.attention) {
    case 'reconciliation':
      return `It is not clear whether LHDN has this ${noun}.`
    case 'login_refused':
      return 'LHDN refused the login details of this company.'
    case 'unexpected':
      return 'Something went wrong in this app.'
    case 'timed_out':
      return 'The app no longer tries by itself.'
    default:
      return ''
  }
})

const waitingText = computed(() => {
  switch (submission.problem) {
    case 'login_refused':
      return `Not sent: LHDN refused the login details of this company. Replace them, and then send the ${noun}.`
    case 'unavailable':
      return submission.retry_at
        ? `LHDN could not be reached. The app tries again by itself at ${formatDateTime(submission.retry_at)}.`
        : 'LHDN could not be reached for a day, so the app stopped trying.'
    case 'unexpected':
      return 'Not sent, because something went wrong in this app. Try to send it again.'
    default:
      return `LHDN has not received this ${noun} yet.`
  }
})

const reconciliationText = computed(() => {
  if (submission.problem === 'not_found') {
    return `The app sent this ${noun} without a clear answer. A later search shows that LHDN does not have this ${noun}.`
  }
  const next = submission.retry_at ? ` The app looks for it again at ${formatDateTime(submission.retry_at)}.` : ''
  return `The app sent this ${noun}, but could not find out whether LHDN received it.${next}`
})

const resultText = computed(() => {
  const next = submission.retry_at
    ? `The app asks again by itself at ${formatDateTime(submission.retry_at)}.`
    : 'The app no longer asks by itself.'
  switch (submission.problem) {
    case 'login_refused':
      return 'LHDN refused the login details of this company, so the app cannot ask for the result. Replace them, and then check again.'
    case 'cancelled':
      return `This ${noun} was cancelled on the website of LHDN.`
    case 'unexpected':
      return 'The result is not known, because something went wrong in this app. Try to check it again.'
    case 'reasons_missing':
      return `LHDN says that this ${noun} is invalid, but the reasons could not be loaded yet. ${next}`
    case 'unavailable':
      return `LHDN gave no clear answer about whether it is valid. ${next}`
    default:
      return `LHDN has not said yet whether it is valid. ${next}`
  }
})

// A new note takes the place of a refused one.
const canBeSent = computed(() => noun === 'invoice' || !isRefusedNote(invoice.status))

const isWithLhdn = computed(() => ['submitted', 'valid', 'invalid', 'cancelled'].includes(invoice.status))

async function show(changed: AnyDocument, text: string) {
  isShowing = true
  emit('updated', changed)
  message.value = text
  // The button that was used may be gone, and the browser would lose the focus with it.
  await nextTick()
  isShowing = false
  heading.value?.focus()
}

// The page refreshes itself while the invoice waits, so the user learns about a new status here.
watch(() => invoice.status, async (status, previous) => {
  if (isShowing || !['queued', 'submitted'].includes(previous)) {
    return
  }
  message.value = `The status is now ${noteStatusLabel(status)}.`
  const focused = document.activeElement
  await nextTick()
  if (focused && !focused.isConnected) {
    heading.value?.focus()
  }
})

async function send() {
  message.value = ''
  const response = await request<{ data: AnyDocument }>(`${invoiceUrl}/send`, 'POST', undefined, { action: 'sent' })
  if (response?.body) {
    const { data } = response.body
    emit('sent')
    await show(data, data.status === 'queued' ? `The ${noun} is being sent. This page shows the result by itself.` : '')
  }
  else if (isDelayed.value) {
    emit('sent')
    await showDelayed()
  }
}

/** The server saved a part, so the page shows how the invoice stands now, below the message. */
async function showDelayed() {
  try {
    const { data } = await $fetch<{ data: AnyDocument }>(invoiceUrl)
    await show(data, '')
  }
  catch {
    // The message already says what the user can do.
  }
}

async function askLhdn() {
  message.value = ''
  const response = await request<{ data: AnyDocument }>(`${invoiceUrl}/check`, 'POST', undefined, { action: 'checked' })
  if (response?.body) {
    const { data } = response.body
    const sameText = data.status === 'valid' ? `LHDN still says that this ${noun} is valid.` : 'There is no result yet.'
    await show(data, data.status === invoice.status ? sameText : 'The status has changed.')
  }
  else if (isDelayed.value) {
    await showDelayed()
  }
}

async function check() {
  isChecking.value = true
  message.value = ''
  requestError.value = ''
  try {
    const { data } = await $fetch<{ data: AnyDocument }>(invoiceUrl)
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

    <p
      v-if="attentionText"
      class="attention"
    >
      <strong>Needs attention:</strong> {{ attentionText }}
    </p>

    <template v-if="isWithLhdn">
      <template v-if="invoice.status === 'valid'">
        <p>
          LHDN confirmed that this {{ noun }} is valid<template v-if="submission.validated_at">
            on {{ formatDateTime(submission.validated_at) }}
          </template>.
        </p>
        <a
          v-if="submission.validation_link"
          :href="submission.validation_link"
          target="_blank"
          rel="noopener noreferrer"
          class="link"
        >View on LHDN’s website (opens in a new tab)</a>
        <p v-else>
          LHDN gave no link to this {{ noun }}, so the PDF has no QR code.
        </p>
      </template>
      <p v-else-if="invoice.status === 'cancelled'">
        This {{ noun }} is cancelled, so it does not count as an e-Invoice.
      </p>
      <template v-else-if="invoice.status === 'invalid'">
        <p>LHDN found this {{ noun }} invalid, so it does not count as an e-Invoice and cannot be sent again as it is:</p>
        <InvoiceSubmissionErrors :errors="submission.errors" />
      </template>
      <template v-else>
        <p v-if="submission.submitted_at">
          LHDN received this {{ noun }} on {{ formatDateTime(submission.submitted_at) }}.
        </p>
        <p v-if="submission.is_connected">
          {{ resultText }}
        </p>
        <p v-else>
          This company is not connected to MyInvois, so the app cannot ask LHDN whether the {{ noun }} is valid.
        </p>
        <NuxtLink
          v-if="!submission.is_connected || submission.problem === 'login_refused'"
          :to="`${paths.page}/myinvois`"
          class="link"
        >
          MyInvois connection
        </NuxtLink>
      </template>
      <!-- A valid invoice too, because somebody can cancel it on LHDN's website. -->
      <div
        v-if="submission.is_connected && ['submitted', 'valid'].includes(invoice.status)"
        class="actions"
      >
        <button
          type="button"
          :disabled="isPending"
          @click="askLhdn"
        >
          Check with LHDN
        </button>
      </div>
      <p
        v-if="submission.uuid"
        class="document-id"
      >
        LHDN document ID: {{ submission.uuid }}
      </p>
    </template>
    <template v-else>
      <template v-if="invoice.status === 'rejected'">
        <p>LHDN rejected this {{ noun }}:</p>
        <InvoiceSubmissionErrors :errors="submission.errors" />
      </template>
      <template v-else-if="invoice.status === 'needs_reconciliation'">
        <p>{{ reconciliationText }}</p>
        <p>
          To avoid a duplicate, the app does not send it again by itself. The button below searches first, and sends the
          {{ noun }} only if LHDN does not have it.
        </p>
      </template>
      <p v-else-if="submission.is_connected">
        {{ waitingText }}
      </p>

      <p v-if="!submission.is_connected">
        This company is not connected to MyInvois, so the {{ noun }} cannot be sent.
      </p>
      <NuxtLink
        v-if="!submission.is_connected || submission.problem === 'login_refused'"
        :to="`${paths.page}/myinvois`"
        class="link"
      >
        MyInvois connection
      </NuxtLink>
      <div
        v-if="submission.is_connected && canBeSent"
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

.attention {
  color: #92400e;
}

.document-id {
  overflow-wrap: anywhere;
}
</style>
