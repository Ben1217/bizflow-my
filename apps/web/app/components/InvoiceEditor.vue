<script setup lang="ts">
import type { TaxRateOption } from '~/composables/useAllTaxRates'
import type { Invoice } from '~/composables/useInvoiceForm'

// Without an invoice it starts a new one.
const { initial, taxRates } = defineProps<{ initial: Invoice | null, taxRates: TaxRateOption[] }>()
const emit = defineEmits<{ created: [id: string], issued: [invoice: Invoice] }>()

const {
  header, customerName, lines, saved, content, isDirty, totals, fieldErrors, requestError, isPending, hasConflict,
  canAddLine, lineTotal, lineErrors, addLine, save, show,
} = useInvoiceForm(initial, taxRates)

const paths = useCompanyPaths()
const { isLeaving, saveNow, saveRest } = useAutosave({
  content, isDirty, isPending, hasConflict, save, ownPath: () => `${paths.page}/invoices/${saved.value?.id}`,
})

const formElement = useTemplateRef('formElement')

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
</script>

<template>
  <form
    ref="formElement"
    @submit.prevent="submit"
  >
    <InvoiceFields
      v-model:header="header"
      v-model:customer-name="customerName"
      v-model:lines="lines"
      :tax-rates="taxRates"
      :field-errors="fieldErrors"
      :line-errors="lineErrors"
      :line-total="lineTotal"
      :totals="totals"
      :can-add-line="canAddLine"
      @add-line="addLine"
    />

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
</style>
