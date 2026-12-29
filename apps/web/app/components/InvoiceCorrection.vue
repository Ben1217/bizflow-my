<script setup lang="ts">
import type { TaxRateOption } from '~/composables/useAllTaxRates'
import type { ReviewedCorrection } from '~/composables/useInvoiceCorrection'
import type { Invoice } from '~/composables/useInvoiceForm'

const { invoice, taxRates } = defineProps<{ invoice: Invoice, taxRates: TaxRateOption[] }>()
// "loaded" is a newer version of the invoice, after somebody else changed it.
const emit = defineEmits<{ corrected: [invoice: Invoice], loaded: [invoice: Invoice], close: [] }>()

const paths = useCompanyPaths()
const {
  header, customerName, lines, preview, canAddLine, addLine, lineErrors, url, customerDetails, companyDetails, isOtherCustomer,
  isDirty, newerDetails, problems, fieldErrors, requestError, isPending, hasConflict, compareDetails, showProblems, review,
} = useInvoiceCorrection(invoice, taxRates)
const { mayLeave } = useLeaveGuard(isDirty)

const heading = useTemplateRef('heading')
const formElement = useTemplateRef('formElement')
const alert = useTemplateRef('alert')

const reviewed = shallowRef<ReviewedCorrection>()
const isConflictShown = ref(false)

const lineTotal = (line: { key: number }) => preview.value.lines[lines.value.findIndex(({ key }) => key === line.key)]?.total
const concerns = (record: string) => Object.keys(fieldErrors.value).some(name => name.startsWith(`${record}.`))
// The form cannot change these.
const problemLinks = computed(() => [
  ...('connection' in fieldErrors.value ? [{ label: 'Open the MyInvois connection', to: `${paths.page}/myinvois` }] : []),
  ...(concerns('company') ? [{ label: 'Open the company profile', to: `${paths.page}/profile` }] : []),
  ...(concerns('customer') ? [{ label: 'Open the customer', to: `${paths.page}/customers/${header.customer_id}` }] : []),
])

async function focusFirstProblem() {
  await nextTick()
  const marked = formElement.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  ;(marked ?? alert.value)?.focus()
}

async function startReview() {
  // The button is not really disabled meanwhile, because the browser would take the focus away.
  if (isPending.value) {
    return
  }
  reviewed.value = await review() ?? undefined
  if (hasConflict.value) {
    isConflictShown.value = true
  }
  else if (!reviewed.value) {
    await focusFirstProblem()
  }
}

function showConflict(message: string) {
  requestError.value = message
  isConflictShown.value = true
}

async function showRefusal(errors: FieldErrors) {
  showProblems(errors)
  await focusFirstProblem()
}

function goBack() {
  if (mayLeave()) {
    emit('close')
  }
}

// The user may have just changed the customer in another tab.
function onVisibilityChange() {
  if (!document.hidden) {
    compareDetails()
  }
}

onMounted(() => {
  heading.value?.focus()
  compareDetails()
  document.addEventListener('visibilitychange', onVisibilityChange)
})
onBeforeUnmount(() => document.removeEventListener('visibilitychange', onVisibilityChange))
</script>

<template>
  <div class="correction">
    <div class="intro">
      <h2
        ref="heading"
        tabindex="-1"
      >
        Correct this invoice
      </h2>
      <p>
        It keeps its number and its issue date{{ invoice.issue_date ? `, ${formatDate(invoice.issue_date)}` : '' }}.
        Nothing is saved before you have seen the review.
      </p>
    </div>
    <aside aria-labelledby="reasons-heading">
      <h2 id="reasons-heading">
        What LHDN said
      </h2>
      <InvoiceSubmissionErrors
        v-if="invoice.lhdn?.errors.length"
        :errors="invoice.lhdn.errors"
      />
      <p v-else>
        LHDN gave no reason.
      </p>
    </aside>
    <form
      ref="formElement"
      @submit.prevent="startReview"
    >
      <InvoiceFields
        v-model:header="header"
        v-model:customer-name="customerName"
        v-model:lines="lines"
        :tax-rates="taxRates"
        :field-errors="fieldErrors"
        :line-errors="lineErrors"
        :line-total="lineTotal"
        :totals="preview.totals"
        :can-add-line="canAddLine"
        @add-line="addLine"
      >
        <div class="choices">
          <fieldset v-if="isOtherCustomer">
            <legend>Customer details</legend>
            <p>Another customer always brings the details of today.</p>
          </fieldset>
          <InvoiceDetailsChoice
            v-else
            v-model="customerDetails"
            name="customer_details"
            legend="Customer details"
            :newer="newerDetails && newerDetails.customer"
            :link="`${paths.page}/customers/${invoice.customer_id}`"
            link-label="Open the customer"
          />
          <InvoiceDetailsChoice
            v-model="companyDetails"
            name="company_details"
            legend="Company details"
            :newer="newerDetails && newerDetails.company"
            :link="`${paths.page}/profile`"
            link-label="Open the company profile"
          />
        </div>
      </InvoiceFields>
      <div
        v-if="requestError"
        ref="alert"
        role="alert"
        tabindex="-1"
        class="error"
      >
        <p>{{ requestError }}</p>
        <ul v-if="problems.length">
          <li
            v-for="problem in problems"
            :key="problem"
          >
            {{ problem }}
          </li>
        </ul>
      </div>
      <p
        v-if="problemLinks.length"
        class="problem-links"
      >
        <NuxtLink
          v-for="{ label, to } in problemLinks"
          :key="to"
          :to="to"
          target="_blank"
        >
          {{ label }} (opens in a new tab)
        </NuxtLink>
      </p>
      <div class="actions">
        <button
          type="submit"
          :aria-disabled="isPending"
        >
          {{ isPending ? 'Checking…' : 'Review correction' }}
        </button>
        <button
          type="button"
          @click="goBack"
        >
          Back without changes
        </button>
      </div>
    </form>
  </div>
  <CorrectionReviewDialog
    v-if="reviewed"
    :url="url"
    :number="invoice.number"
    :correction="reviewed"
    @corrected="changed => emit('corrected', changed)"
    @refused="showRefusal"
    @conflict="showConflict"
    @close="reviewed = undefined"
  />
  <InvoiceConflictDialog
    v-if="isConflictShown"
    title="This invoice changed somewhere else"
    :url="`${paths.api}/invoices/${encodeURIComponent(invoice.id)}`"
    :message="requestError"
    @loaded="newer => emit('loaded', newer)"
    @close="isConflictShown = false"
  />
</template>

<style scoped>
.correction {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
}

.intro h2 {
  margin-bottom: 0;
}

aside {
  align-self: start;
  margin-bottom: 1rem;
  padding: 0 1rem;
  border: 1px solid #d1d5db;
  border-left: 4px solid #b91c1c;
  border-radius: 0.5rem;
  background: #fff;
}

aside h2 {
  font-size: 1.125rem;
}

.choices {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 0 1rem;
}

.choices > fieldset {
  min-width: 0;
  margin: 0 0 1rem;
  border: 1px solid #d1d5db;
  border-radius: 0.5rem;
}

.choices legend {
  font-weight: 600;
}

.error {
  color: #b91c1c;
}

.problem-links,
.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem 1rem;
}

.problem-links a {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  color: #1d4ed8;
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
  .choices {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

/* Beside the form, and in view while the user scrolls it. On a narrower screen the lines need the whole width. */
@media (min-width: 1440px) {
  .correction {
    grid-template-columns: minmax(0, 1fr) 17rem;
    gap: 0 1.5rem;
  }

  .intro {
    grid-column: 1 / -1;
  }

  aside {
    position: sticky;
    top: 1rem;
    grid-column: 2;
    grid-row: 2;
  }

  form {
    grid-column: 1;
    grid-row: 2;
  }
}
</style>
