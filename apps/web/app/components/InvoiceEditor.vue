<script setup lang="ts">
import type { TaxRateOption } from '~/composables/useAllTaxRates'
import type { EditedLine, Invoice } from '~/composables/useInvoiceForm'

// Without an invoice it starts a new one.
const { initial, taxRates } = defineProps<{ initial: Invoice | null, taxRates: TaxRateOption[] }>()
const emit = defineEmits<{ created: [id: string] }>()

interface NamedRecord { id: string, name: string }

const {
  header, customerName, lines, saved, isDirty, totals, fieldErrors, requestError, isPending, canAddLine,
  lineTotal, lineErrors, addLine, save,
} = useInvoiceForm(initial, taxRates)

const customersUrl = `${useCompanyPaths().api}/customers`
const formElement = useTemplateRef('formElement')
const addButton = useTemplateRef('addButton')

const saveStatus = computed(() => {
  if (isDirty.value) {
    return 'Not saved'
  }
  return saved.value ? 'Saved' : ''
})

async function submit() {
  const isNew = saved.value === null
  const invoice = await save()

  if (invoice && isNew) {
    emit('created', invoice.id)
  }
  if (requestError.value) {
    await nextTick()
    formElement.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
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
  // In a select and in the product picker, the arrows choose an option.
  else if (['ArrowUp', 'ArrowDown'].includes(event.key) && target.matches('input:not([role="combobox"])')) {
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
    <div class="lines">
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

    <p
      v-if="requestError"
      role="alert"
      class="error"
    >
      {{ requestError }}
    </p>
    <div class="actions">
      <!-- Not really disabled, because the browser would take the focus away. save() ignores a second press. -->
      <button
        type="submit"
        :aria-disabled="isPending"
      >
        {{ isPending ? 'Saving…' : 'Save' }}
      </button>
      <span role="status">{{ saveStatus }}</span>
    </div>
  </form>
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

.actions {
  display: flex;
  align-items: center;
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

@media (min-width: 768px) {
  .header {
    grid-template-columns: 2fr 1fr 2fr;
  }
}
</style>
