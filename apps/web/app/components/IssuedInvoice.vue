<script setup lang="ts">
import type { Invoice } from '~/composables/useInvoiceForm'

const { invoice, takesFocus } = defineProps<{
  invoice: Invoice
  // When it replaces the editor, whose focused button is gone.
  takesFocus: boolean
  // What the user just did.
  notice?: string
}>()
const emit = defineEmits<{ updated: [invoice: Invoice], sent: [], correct: [] }>()

const pdfUrl = `${useCompanyPaths().api}/invoices/${encodeURIComponent(invoice.id)}/pdf`

const { requestError, isPending, duplicate } = useDuplicateInvoice()
const container = useTemplateRef('container')

const details = computed(() => [
  { label: 'Status', value: invoiceStatusLabel(invoice.status) },
  { label: 'Issue date', value: invoice.issue_date && formatDate(invoice.issue_date) },
  { label: 'Due date', value: invoice.due_date && formatDate(invoice.due_date) },
  { label: 'Payment terms', value: invoice.payment_terms },
])

const canBeCorrected = computed(() => isCorrectable(invoice.status))

const pdfHint = computed(() => qrCodeHint('invoice', invoice.status, invoice.lhdn))

onMounted(() => {
  if (takesFocus) {
    container.value?.focus()
    // The focus alone does not scroll, because a part of this is already in view.
    container.value?.scrollIntoView({ block: 'start' })
  }
})
</script>

<template>
  <div
    ref="container"
    tabindex="-1"
  >
    <p
      v-if="notice"
      role="status"
    >
      {{ notice }}
    </p>
    <RefusedNotes :invoice="invoice" />
    <p v-if="canBeCorrected">
      LHDN refused this invoice, so you can correct it. It keeps its number.
    </p>
    <p v-else>
      This invoice is issued, so it can no longer be changed.
    </p>
    <p
      v-if="requestError"
      role="alert"
      class="request-error"
    >
      {{ requestError }}
    </p>
    <div class="actions">
      <button
        v-if="canBeCorrected"
        type="button"
        @click="emit('correct')"
      >
        Correct invoice
      </button>
      <!-- Not a NuxtLink, because the server answers with a file and not with a page. -->
      <a
        :href="pdfUrl"
        class="link"
      >Download PDF</a>
      <button
        type="button"
        :disabled="isPending"
        @click="duplicate(invoice.id)"
      >
        Duplicate
      </button>
    </div>
    <p v-if="pdfHint">
      {{ pdfHint }}
    </p>
    <dl class="details">
      <div
        v-for="{ label, value } in details"
        :key="label"
      >
        <dt>{{ label }}</dt>
        <dd>{{ value || '–' }}</dd>
      </div>
    </dl>

    <InvoiceSubmission
      v-if="invoice.lhdn"
      noun="invoice"
      :invoice="invoice"
      :submission="invoice.lhdn"
      @updated="changed => emit('updated', changed)"
      @sent="emit('sent')"
    />

    <InvoiceCancellation
      v-if="invoice.cancellation"
      :invoice="invoice"
      :cancellation="invoice.cancellation"
      @updated="changed => emit('updated', changed)"
    />

    <InvoiceTimeline
      v-if="invoice.timeline"
      :events="invoice.timeline"
    />

    <div class="parties">
      <InvoiceParty
        v-if="invoice.seller"
        heading="Seller"
        :party="invoice.seller"
      />
      <InvoiceParty
        v-if="invoice.buyer"
        heading="Buyer"
        :party="invoice.buyer"
      />
    </div>

    <section>
      <h2 id="lines-heading">
        Lines
      </h2>
      <!-- Can get the focus, so that the arrow keys can scroll it on a small screen. -->
      <div
        class="table-frame"
        role="region"
        aria-labelledby="lines-heading"
        tabindex="0"
      >
        <table>
          <thead>
            <tr>
              <th scope="col">
                No.
              </th>
              <th scope="col">
                Description
              </th>
              <th
                scope="col"
                class="number"
              >
                Quantity
              </th>
              <th
                scope="col"
                class="number"
              >
                Price (RM)
              </th>
              <th
                scope="col"
                class="number"
              >
                Discount (RM)
              </th>
              <th
                scope="col"
                class="number"
              >
                Before tax (RM)
              </th>
              <th scope="col">
                Tax rate
              </th>
              <th
                scope="col"
                class="number"
              >
                Tax (RM)
              </th>
              <th
                scope="col"
                class="number"
              >
                Total (RM)
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="(line, index) in invoice.lines"
              :key="index"
            >
              <td>{{ index + 1 }}</td>
              <th
                scope="row"
                class="description"
              >
                {{ line.description }}
              </th>
              <td class="amount">
                {{ formatQuantity(line.quantity) }} {{ line.unit_code }}
              </td>
              <td class="amount">
                {{ formatMoney(formatPrice(line.unit_price)) }}
              </td>
              <td class="amount">
                {{ formatMoney(line.discount) }}
              </td>
              <td class="amount">
                {{ formatMoney(line.taxable) }}
              </td>
              <td>
                {{ line.tax_name }}
                <div v-if="line.tax_exemption_reason">
                  {{ line.tax_exemption_reason }}
                </div>
              </td>
              <td class="amount">
                {{ formatMoney(line.tax) }}
              </td>
              <td class="amount">
                {{ formatMoney(line.total) }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section>
      <h2>Tax by type</h2>
      <table class="taxes">
        <thead>
          <tr>
            <th scope="col">
              Type
            </th>
            <th
              scope="col"
              class="number"
            >
              Before tax (RM)
            </th>
            <th
              scope="col"
              class="number"
            >
              Tax (RM)
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="subtotal in invoice.tax_subtotals"
            :key="subtotal.tax_type_code"
          >
            <th scope="row">
              {{ taxTypeLabel(subtotal.tax_type_code) }}
            </th>
            <td class="amount">
              {{ formatMoney(subtotal.taxable) }}
            </td>
            <td class="amount">
              {{ formatMoney(subtotal.tax) }}
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <section>
      <h2>Total</h2>
      <InvoiceTotals
        :totals="invoice"
        :shows-rounding="invoice.round_to_five_sen"
      />
    </section>

    <InvoicePayments
      v-if="invoice.payments"
      :invoice="invoice"
      @updated="changed => emit('updated', changed)"
    />

    <InvoiceNotes
      noun="credit note"
      :invoice-id="invoice.id"
      :notes="invoice.credit_notes"
      :can-create="hasCreditLeft(invoice)"
      explanation="A credit note lowers what the customer owes, and this invoice stays as it is."
      :closed-reason="canHaveNotes(invoice) ? 'Everything on this invoice is credited.' : undefined"
    />
    <InvoiceNotes
      noun="debit note"
      :invoice-id="invoice.id"
      :notes="invoice.debit_notes"
      :can-create="canHaveNotes(invoice)"
      explanation="A debit note raises what the customer owes, and this invoice stays as it is."
    />

    <section v-if="invoice.notes">
      <h2>Notes</h2>
      <p class="notes">
        {{ invoice.notes }}
      </p>
    </section>
  </div>
</template>

<style scoped src="~/assets/list-page.css"></style>

<style scoped>
.details {
  max-width: 24rem;
}

.details > div {
  display: flex;
  gap: 1rem;
  justify-content: space-between;
  padding: 0.25rem 0;
}

.details dd {
  margin: 0;
  text-align: right;
  overflow-wrap: anywhere;
}

.parties {
  display: grid;
  gap: 0 2rem;
}

.description {
  min-width: 12rem;
}

tbody th {
  font-weight: inherit;
}

.number,
td.amount {
  text-align: right;
}

.taxes {
  max-width: 36rem;
}

/* Three buttons do not fit beside each other on a phone. */
.actions {
  flex-wrap: wrap;
}

/* Keeps the line breaks that the user typed. */
.notes {
  white-space: pre-line;
  overflow-wrap: anywhere;
}

@media (min-width: 768px) {
  .parties {
    grid-template-columns: 1fr 1fr;
  }
}
</style>
