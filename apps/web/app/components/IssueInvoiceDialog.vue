<script setup lang="ts">
import type { Invoice } from '~/composables/useInvoiceForm'

// Show it with v-if, so that it opens at once.
const { invoice, issueKey } = defineProps<{
  // As it was saved, because that is what will be issued.
  invoice: Invoice
  // The same for every attempt, so that the server issues the invoice only once.
  issueKey: string
}>()
const emit = defineEmits<{ issued: [invoice: Invoice], conflict: [message: string], close: [] }>()

const paths = useCompanyPaths()
const { fieldErrors, requestError, isPending, hasConflict, request } = useRecordRequests('invoice')
const dialog = useTemplateRef('dialog')

const problems = computed(() => Object.values(fieldErrors.value).flatMap(messages => messages ?? []))

/** Text that the PDF would leave out or print wrongly. */
interface UnprintableText { field: string, message: string }

const CHECK_TIMEOUT_MS = 20_000

const unprintable = ref<UnprintableText[]>([])
const isChecking = ref(true)
const checkFailed = ref(false)
const hasWarning = computed(() => checkFailed.value || unprintable.value.length > 0 || Boolean(invoice.customer_tin_warning))

const concerns = (record: string) => [...Object.keys(fieldErrors.value), ...unprintable.value.map(({ field }) => field)]
  .some(name => name.startsWith(`${record}.`))
const isNotConnected = computed(() => 'connection' in fieldErrors.value)
const concernsCustomer = computed(() => concerns('customer') || Boolean(invoice.customer_tin_warning))

async function checkText() {
  try {
    const { data } = await $fetch<{ data: UnprintableText[] }>(
      `${paths.api}/invoices/${encodeURIComponent(invoice.id)}/unprintable-text`,
      { timeout: CHECK_TIMEOUT_MS },
    )
    unprintable.value = data
  }
  catch {
    // Only a warning is lost, so the user may still issue the invoice, and is told so.
    checkFailed.value = true
  }
  finally {
    isChecking.value = false
  }
}

async function issue() {
  // The button is not really disabled meanwhile, because the browser would take the focus away.
  if (isPending.value || isChecking.value) {
    return
  }
  const response = await request<{ data: Invoice }>(
    `${paths.api}/invoices/${encodeURIComponent(invoice.id)}/issue`,
    'POST',
    { version: invoice.version },
    { action: 'issued', headers: { 'Idempotency-Key': issueKey } },
  )

  if (response?.body) {
    dialog.value?.close()
    emit('issued', response.body.data)
  }
  else if (hasConflict.value) {
    dialog.value?.close()
    emit('conflict', requestError.value)
  }
}

function keepOpenWhileIssuing(event: Event) {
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

onMounted(() => {
  dialog.value?.showModal()
  checkText()
})
</script>

<template>
  <dialog
    ref="dialog"
    aria-labelledby="issue-title"
    aria-describedby="issue-message"
    @cancel="keepOpenWhileIssuing"
    @close="onClose"
  >
    <h2 id="issue-title">
      Issue this invoice?
    </h2>
    <dl>
      <div>
        <dt>Customer</dt>
        <dd>{{ invoice.customer_name ?? '–' }}</dd>
      </div>
      <div>
        <dt>Total payable</dt>
        <dd>RM {{ formatMoney(invoice.total_payable) }}</dd>
      </div>
    </dl>
    <p id="issue-message">
      The invoice gets its number and today’s date, and its products are taken from the stock.
      This cannot be undone: an issued invoice can no longer be changed or deleted.
    </p>
    <p v-if="invoice.customer_tin_warning">
      <strong>Warning:</strong> {{ invoice.customer_tin_warning }}
    </p>
    <div role="status">
      <p v-if="isChecking">
        Checking the text for the PDF…
      </p>
      <p v-else-if="checkFailed">
        Warning: the text could not be checked, so the PDF may leave out some characters.
      </p>
      <template v-else-if="unprintable.length">
        <p>
          <strong>Warning:</strong> The PDF cannot print some of the text correctly. It would be missing or wrong here:
        </p>
        <ul>
          <li
            v-for="{ field, message } in unprintable"
            :key="field"
          >
            {{ message }}
          </li>
        </ul>
        <p>To correct it, cancel and change the text first.</p>
      </template>
    </div>
    <div
      role="alert"
      class="error"
    >
      <template v-if="problems.length">
        <p>The invoice was not issued. Complete or correct this first:</p>
        <ul>
          <li
            v-for="problem in problems"
            :key="problem"
          >
            {{ problem }}
          </li>
        </ul>
      </template>
      <p v-else-if="requestError">
        {{ requestError }}
      </p>
    </div>
    <p
      v-if="isNotConnected || concerns('company') || concernsCustomer"
      class="links"
    >
      <NuxtLink
        v-if="isNotConnected"
        :to="`${paths.page}/myinvois`"
      >
        Open the MyInvois connection
      </NuxtLink>
      <NuxtLink
        v-if="concerns('company')"
        :to="`${paths.page}/profile`"
      >
        Open the company profile
      </NuxtLink>
      <NuxtLink
        v-if="concernsCustomer"
        :to="`${paths.page}/customers/${invoice.customer_id}`"
      >
        Open the customer
      </NuxtLink>
    </p>
    <div class="actions">
      <button
        type="button"
        :aria-disabled="isPending || isChecking"
        @click="issue"
      >
        {{ isPending ? 'Issuing…' : hasWarning ? 'Issue anyway' : 'Issue invoice' }}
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

dl > div {
  display: flex;
  gap: 1rem;
  justify-content: space-between;
}

dd {
  margin: 0;
  text-align: right;
  overflow-wrap: anywhere;
}

.error {
  color: #b91c1c;
}

li {
  overflow-wrap: anywhere;
}

.links,
.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 1rem;
}

.links a {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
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
