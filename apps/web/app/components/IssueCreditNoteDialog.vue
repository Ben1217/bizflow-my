<script setup lang="ts">
import type { CreditNote } from '~/composables/useCreditNote'
import type { ReviewedCreditNote } from '~/composables/useCreditNoteForm'
import type { Invoice } from '~/composables/useInvoiceForm'

// Show it with v-if, so that it opens at once.
const { url, invoice, creditNote, issueKey } = defineProps<{
  url: string
  invoice: Invoice
  creditNote: ReviewedCreditNote
  // The same for every attempt, so that the server issues the note only once.
  issueKey: string
}>()
const emit = defineEmits<{ issued: [note: CreditNote], refused: [errors: FieldErrors], close: [] }>()

const { fieldErrors, requestError, isPending, request } = useRecordRequests('credit note')
const dialog = useTemplateRef('dialog')

const rows = computed(() => creditNote.input.map(({ line, quantity, goods_returned: returned }) => {
  const details = invoice.lines[line - 1]
  const goods = details?.product_id ? `, goods ${returned ? 'came back' : 'did not come back'}` : ''
  return {
    line,
    description: details?.description,
    credited: quantity === undefined ? 'Amount only' : `${formatQuantity(quantity)} ${details?.unit_code}${goods}`,
    total: creditNote.preview.lines.find(item => item.line === line)?.total ?? '',
  }
}))
const returnsGoods = computed(() => creditNote.input.some(({ goods_returned: returned }) => returned))

async function issue() {
  // A double click arrives before the button shows that it is busy.
  if (isPending.value) {
    return
  }
  const response = await request<{ data: CreditNote }>(
    url, 'POST', { reason: creditNote.reason, lines: creditNote.input }, { action: 'issued', headers: { 'Idempotency-Key': issueKey } },
  )

  if (response?.body) {
    dialog.value?.close()
    emit('issued', response.body.data)
  }
  else if (Object.keys(fieldErrors.value).length > 0) {
    // The form has the fields that are wrong.
    dialog.value?.close()
    emit('refused', fieldErrors.value)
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

onMounted(() => dialog.value?.showModal())
</script>

<template>
  <dialog
    ref="dialog"
    aria-labelledby="issue-note-title"
    aria-describedby="issue-note-message"
    @cancel="keepOpenWhileIssuing"
    @close="onClose"
  >
    <h2 id="issue-note-title">
      Issue this credit note?
    </h2>
    <p id="issue-note-message">
      It is for invoice {{ invoice.number }} and gets its own number. It cannot be changed afterwards, only cancelled. It is
      not sent to LHDN yet.
    </p>
    <ul>
      <li
        v-for="row in rows"
        :key="row.line"
      >
        <span>
          {{ row.line }}. {{ row.description }}
          <small>{{ row.credited }}</small>
        </span>
        <span class="total">RM {{ formatMoney(row.total) }}</span>
      </li>
    </ul>
    <InvoiceTotals
      :totals="creditNote.preview"
      final-label="Total credited"
      :shows-rounding="Number(creditNote.preview.rounding) !== 0"
    />
    <p v-if="returnsGoods">
      The goods that came back are added to the stock again, if the invoice took them from the stock.
    </p>
    <p class="reason">
      Reason: {{ creditNote.reason }}
    </p>
    <form @submit.prevent="issue">
      <p
        v-if="requestError"
        role="alert"
        class="error"
      >
        {{ requestError }}
      </p>
      <div class="actions">
        <button
          type="submit"
          :aria-disabled="isPending"
        >
          {{ isPending ? 'Issuing…' : 'Issue credit note' }}
        </button>
        <button
          type="button"
          :disabled="isPending"
          @click="dialog?.close()"
        >
          Back to the form
        </button>
      </div>
    </form>
  </dialog>
</template>

<style scoped>
dialog {
  box-sizing: border-box;
  width: min(36rem, calc(100vw - 2rem));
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

ul {
  margin: 0;
  padding: 0;
  list-style: none;
}

li {
  display: flex;
  gap: 1rem;
  justify-content: space-between;
  padding: 0.5rem 0;
  border-bottom: 1px solid #d1d5db;
  overflow-wrap: anywhere;
}

small {
  display: block;
  color: #4b5563;
  font-size: inherit;
}

.total {
  white-space: nowrap;
}

/* Keeps the line breaks that the user typed. */
.reason {
  white-space: pre-line;
  overflow-wrap: anywhere;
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
