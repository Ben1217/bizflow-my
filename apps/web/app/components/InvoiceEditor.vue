<script setup lang="ts">
import type { TaxRateOption } from '~/composables/useAllTaxRates'
import type { EditedLine, Invoice } from '~/composables/useInvoiceForm'

// Without an invoice it starts a new one.
const { initial, taxRates } = defineProps<{ initial: Invoice | null, taxRates: TaxRateOption[] }>()
const emit = defineEmits<{ created: [id: string], issued: [invoice: Invoice] }>()

interface NamedRecord { id: string, name: string }

const {
  header, customerName, lines, saved, content, isDirty, totals, fieldErrors, requestError, isPending, hasConflict,
  canAddLine, lineTotal, lineErrors, addLine, save, show,
} = useInvoiceForm(initial, taxRates)

const paths = useCompanyPaths()
const customersUrl = `${paths.api}/customers`
const { isLeaving, saveNow, saveRest } = useAutosave({
  content, isDirty, isPending, hasConflict, save, ownPath: () => `${paths.page}/invoices/${saved.value?.id}`,
})

const formElement = useTemplateRef('formElement')
const addButton = useTemplateRef('addButton')

const saveStatus = computed(() => {
  if (isPending.value) {
    return 'Saving…'
  }
  if (isDirty.value) {
    return 'Not saved'
  }
  return saved.value ? 'Saved' : ''
})

// While the user leaves, showing the new address would take them back here.
const createdId = computed(() => isLeaving.value ? undefined : saved.value?.id)
if (!initial) {
  watch(createdId, id => id && emit('created', id), { once: true })
}

const isConflictShown = ref(false)
watch(hasConflict, (value) => {
  isConflictShown.value = value
})

async function showNewer(invoice: Invoice) {
  if (invoice.status !== 'draft') {
    emit('issued', invoice)
    return
  }
  show(invoice)
  // The field that had the focus may be on a line that is gone.
  await nextTick()
  formElement.value?.querySelector('input')?.focus()
}

// Only here and not after an autosave, which must not take the focus away from someone who types.
async function submit() {
  await saveNow()
  await focusFirstError()
}

async function focusFirstError() {
  if (requestError.value) {
    await nextTick()
    formElement.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
  }
}

// Kept for as long as the editor is open, so that trying again after a lost connection cannot issue the invoice twice.
const issueKey = crypto.randomUUID()
const isIssueShown = ref(false)

/** Saves first, because the server issues what is saved. */
async function askToIssue() {
  await saveRest()
  if (!saved.value) {
    // A new invoice that nobody typed in yet. The server then lists what it needs.
    await saveNow()
  }

  if (saved.value && !isDirty.value) {
    isIssueShown.value = true
  }
  else if (hasConflict.value) {
    isConflictShown.value = true
  }
  else {
    await focusFirstError()
  }
}

function showIssueConflict(message: string) {
  requestError.value = message
  hasConflict.value = true
  // Not left to the watcher above, which only sees a change.
  isConflictShown.value = true
}

// Not before, because the list is long and a product already brings its unit.
const needsUnitCodes = ref(false)

function onLineFocus(event: FocusEvent) {
  if ((event.target as HTMLElement).matches('[list]')) {
    needsUnitCodes.value = true
  }
}

async function focusField(line: EditedLine | undefined, field: string) {
  await nextTick()
  const element = line ? document.getElementById(lineFieldId(line.key, field)) : addButton.value
  element?.focus()
  // As the Tab key does, so that typing replaces the old value.
  if (element instanceof HTMLInputElement) {
    element.select()
  }
}

async function addLineAndFocus() {
  addLine()
  await focusField(lines.value.at(-1), 'product_id')
}

async function removeLine(index: number) {
  lines.value.splice(index, 1)
  // The next line has moved up to this position.
  await focusField(lines.value[index] ?? lines.value[index - 1], 'product_id')
}

async function goToNextLine(index: number) {
  if (index === lines.value.length - 1) {
    await addLineAndFocus()
    return
  }
  await focusField(lines.value[index + 1], 'product_id')
}

function onLineKeydown(event: KeyboardEvent, index: number) {
  const target = event.target as HTMLElement
  const field = target.closest<HTMLElement>('[data-field]')?.dataset.field
  // The product picker marks the keys that it used itself.
  if (event.defaultPrevented || event.isComposing || !field) {
    return
  }

  if (event.key === 'Enter') {
    event.preventDefault()
    goToNextLine(index)
  }
  else if (event.key === 'Delete' && event.altKey) {
    event.preventDefault()
    removeLine(index)
  }
  // In a select, in the product picker and in a field with suggestions, the arrows choose an option.
  else if (['ArrowUp', 'ArrowDown'].includes(event.key) && target.matches('input:not([role="combobox"], [list])')) {
    event.preventDefault()
    const neighbour = lines.value[index + (event.key === 'ArrowUp' ? -1 : 1)]
    if (neighbour) {
      focusField(neighbour, field)
    }
  }
}
</script>

<template>
  <form
    ref="formElement"
    @submit.prevent="submit"
  >
    <div class="header">
      <RecordPicker
        v-model="header.customer_id"
        v-model:text="customerName"
        name="customer_id"
        label="Customer"
        :url="customersUrl"
        :option-label="(customer: NamedRecord) => customer.name"
        :chosen-label="(customer: NamedRecord) => customer.name"
        empty-message="No customer matches."
        :errors="fieldErrors.customer_id"
      />
      <FormField
        v-model="header.due_date"
        name="due_date"
        label="Due date"
        type="date"
        :errors="fieldErrors.due_date"
      />
      <FormField
        v-model="header.payment_terms"
        name="payment_terms"
        label="Payment terms"
        :maxlength="300"
        :errors="fieldErrors.payment_terms"
      />
    </div>

    <h2>Lines</h2>
    <p class="hint">
      Enter goes to the next line and adds one after the last. The up and down arrows move between lines.
      Alt+Delete removes a line. Prices and discounts are in RM.
    </p>
    <div
      class="lines"
      @focusin="onLineFocus"
    >
      <InvoiceLineEditor
        v-for="(line, index) in lines"
        :key="line.key"
        v-model="lines[index]!"
        :number="index + 1"
        :tax-rates="taxRates"
        :errors="lineErrors(line)"
        :total="lineTotal(line)"
        @picked="focusField(line, 'quantity')"
        @remove="removeLine(index)"
        @keydown="onLineKeydown($event, index)"
      />
    </div>
    <LazyUnitCodeList
      v-if="needsUnitCodes"
      id="unit-codes"
    />
    <p
      v-if="fieldErrors.lines"
      class="error"
    >
      {{ fieldErrors.lines.join(' ') }}
    </p>
    <button
      ref="addButton"
      type="button"
      :disabled="!canAddLine"
      @click="addLineAndFocus"
    >
      Add line
    </button>

    <InvoiceTotals
      :totals="totals"
      :shows-rounding="header.round_to_five_sen"
    />
    <div class="footer">
      <FormField
        v-model="header.round_to_five_sen"
        name="round_to_five_sen"
        label="Round the total to five sen"
        type="checkbox"
        :errors="fieldErrors.round_to_five_sen"
      />
      <FormField
        v-model="header.notes"
        name="notes"
        label="Notes"
        type="textarea"
        :maxlength="2000"
        :errors="fieldErrors.notes"
      />
    </div>

    <div class="actions">
      <p
        v-if="requestError"
        role="alert"
        class="error"
      >
        {{ requestError }}
      </p>
      <!-- Not really disabled, because the browser would take the focus away. saveNow() ignores a second press. -->
      <button
        type="submit"
        :aria-disabled="isPending"
      >
        Save
      </button>
      <button
        type="button"
        @click="askToIssue"
      >
        Issue…
      </button>
      <span role="status">{{ saveStatus }}</span>
    </div>
  </form>
  <InvoiceConflictDialog
    v-if="isConflictShown && saved"
    :url="`${paths.api}/invoices/${encodeURIComponent(saved.id)}`"
    :message="requestError"
    @loaded="showNewer"
    @close="isConflictShown = false"
  />
  <IssueInvoiceDialog
    v-if="isIssueShown && saved"
    :invoice="saved"
    :issue-key="issueKey"
    @issued="invoice => emit('issued', invoice)"
    @conflict="showIssueConflict"
    @close="isIssueShown = false"
  />
</template>

<style scoped>
.header {
  display: grid;
  gap: 0 1rem;
}

.lines {
  display: grid;
  gap: 1rem;
  margin-bottom: 1rem;
}

.footer {
  max-width: 36rem;
}

.hint {
  color: #4b5563;
}

.error {
  color: #b91c1c;
}

/* Stays in view, so that "Not saved" is not missed on a long invoice. */
.actions {
  position: sticky;
  bottom: 0;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem 1rem;
  padding: 0.75rem 0;
  border-top: 1px solid #d1d5db;
  background: #f9fafb;
}

.actions .error {
  flex-basis: 100%;
  margin: 0;
}

/* Keeps a field that gets the focus above the bar. */
form :deep(:is(input, select, textarea, button)) {
  scroll-margin-bottom: 9rem;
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

@media (min-width: 768px) {
  .header {
    grid-template-columns: 2fr 1fr 2fr;
  }
}
</style>
