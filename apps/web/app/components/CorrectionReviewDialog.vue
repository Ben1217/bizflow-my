<script setup lang="ts">
import type { ReviewedCorrection } from '~/composables/useInvoiceCorrection'
import type { Invoice } from '~/composables/useInvoiceForm'

// Show it with v-if, so that it opens at once.
const { url, number, correction } = defineProps<{
  // Where to send the correction.
  url: string
  number: string | null
  correction: ReviewedCorrection
}>()
const emit = defineEmits<{ corrected: [invoice: Invoice], refused: [errors: FieldErrors], conflict: [message: string], close: [] }>()

const { fieldErrors, requestError, isPending, hasConflict, request } = useRecordRequests('invoice')
const dialog = useTemplateRef('dialog')
const heading = useTemplateRef('heading')

const preview = computed(() => correction.preview)
const rows = computed(() => correctionRows(preview.value))
const isUnchanged = computed(() => rows.value.length === 0 && !preview.value.is_reordered)

function stockText({ sku, change }: { sku: string, change: string }) {
  return change.startsWith('-')
    ? `${sku}: ${formatQuantity(change.slice(1))} is taken from the stock`
    : `${sku}: ${formatQuantity(change)} comes back to the stock`
}

const taxNotices = computed(() => preview.value.saved_taxes.map(({ line, saved, today }) => {
  const nameOf = (tax: typeof saved) => tax ? `${tax.name} (${formatPercentage(tax.percentage)})` : 'no tax'
  return `Line ${line} keeps ${nameOf(saved)}. ${today ? `Today this rate is ${nameOf(today)}.` : 'This rate no longer exists.'}`
}))

async function correct() {
  // The button is not really disabled meanwhile, because the browser would take the focus away.
  if (isPending.value) {
    return
  }
  const response = await request<{ data: Invoice }>(url, 'POST', correction.body, {
    action: 'corrected', headers: { 'Idempotency-Key': correction.key },
  })

  if (response?.body) {
    dialog.value?.close()
    emit('corrected', response.body.data)
  }
  else if (hasConflict.value) {
    dialog.value?.close()
    emit('conflict', requestError.value)
  }
  else if (Object.keys(fieldErrors.value).length > 0) {
    // Something changed since the review, such as the stock.
    dialog.value?.close()
    emit('refused', fieldErrors.value)
  }
}

function keepOpenWhileSending(event: Event) {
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
  // The browser would choose the first button, and a phone would then skip the changes above it.
  heading.value?.focus()
})
</script>

<template>
  <dialog
    ref="dialog"
    aria-labelledby="correction-title"
    aria-describedby="correction-message"
    @cancel="keepOpenWhileSending"
    @close="onClose"
  >
    <h2
      id="correction-title"
      ref="heading"
      tabindex="-1"
    >
      Correct invoice {{ number }}?
    </h2>
    <p id="correction-message">
      The invoice keeps its number and its issue date, and is sent to LHDN again.
    </p>
    <p v-if="isUnchanged">
      Nothing changes. The same invoice is sent to LHDN again.
    </p>
    <table v-if="rows.length">
      <caption>What will change</caption>
      <thead>
        <tr>
          <th scope="col">
            Field
          </th>
          <th scope="col">
            Before
          </th>
          <th scope="col">
            After
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="(row, index) in rows"
          :key="index"
        >
          <th scope="row">
            {{ row.label }}
          </th>
          <td
            v-if="row.isHidden"
            colspan="2"
          >
            Changed (not shown)
          </td>
          <template v-else>
            <td>{{ row.before }}</td>
            <td>{{ row.after }}</td>
          </template>
        </tr>
      </tbody>
    </table>
    <p v-if="preview.is_reordered">
      The lines are in another order.
    </p>
    <template v-if="preview.stock.length">
      <h3>Stock</h3>
      <ul>
        <li
          v-for="change in preview.stock"
          :key="change.product_id"
        >
          {{ stockText(change) }}
        </li>
      </ul>
    </template>
    <template v-if="taxNotices.length">
      <h3>Tax</h3>
      <ul>
        <li
          v-for="notice in taxNotices"
          :key="notice"
        >
          {{ notice }}
        </li>
      </ul>
    </template>
    <template v-if="preview.warnings.length">
      <p><strong>Warning:</strong> The PDF cannot print some of the text correctly. It would be missing or wrong here:</p>
      <ul>
        <li
          v-for="{ field, message } in preview.warnings"
          :key="field"
        >
          {{ message }}
        </li>
      </ul>
    </template>
    <p
      role="alert"
      class="error"
    >
      {{ requestError }}
    </p>
    <div class="actions">
      <button
        type="button"
        :aria-disabled="isPending"
        @click="correct"
      >
        {{ isPending ? 'Sending…' : 'Correct and send to LHDN' }}
      </button>
      <button
        type="button"
        :disabled="isPending"
        @click="dialog?.close()"
      >
        Go back
      </button>
    </div>
  </dialog>
</template>

<style scoped>
dialog {
  box-sizing: border-box;
  width: min(44rem, calc(100vw - 2rem));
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

h3 {
  margin-bottom: 0;
}

table {
  width: 100%;
  table-layout: fixed;
  border-collapse: collapse;
}

caption {
  font-weight: 600;
  text-align: left;
}

th,
td {
  padding: 0.5rem 0.5rem 0.5rem 0;
  border-bottom: 1px solid #d1d5db;
  text-align: left;
  vertical-align: top;
  overflow-wrap: anywhere;
}

/* Keeps the line breaks of notes. */
td {
  white-space: pre-line;
}

tbody th {
  font-weight: inherit;
}

li {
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
