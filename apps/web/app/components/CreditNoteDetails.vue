<script setup lang="ts">
import type { CreditNote } from '~/composables/useCreditNote'

const { note } = defineProps<{ note: CreditNote }>()
const emit = defineEmits<{ updated: [note: CreditNote] }>()

const paths = useCompanyPaths()
const heading = useTemplateRef('heading')
const isCancelling = ref(false)
const message = ref('')

function goodsOf(line: CreditNote['lines'][number]) {
  // A service has no goods, and an amount never returns any.
  return line.goods_returned === null || line.product_id === null ? '–' : line.goods_returned ? 'Yes' : 'No'
}

async function onCancelled(changed: CreditNote) {
  emit('updated', changed)
  message.value = 'The credit note was cancelled.'
  // The button that opened the dialog is gone, and the browser would lose the focus with it.
  await nextTick()
  heading.value?.focus()
}
</script>

<template>
  <dl class="details">
    <div>
      <dt>Status</dt>
      <dd><strong>{{ creditNoteStatusLabel(note.status) }}</strong></dd>
    </div>
    <div>
      <dt>For invoice</dt>
      <dd>
        <NuxtLink
          :to="`${paths.page}/invoices/${note.invoice.id}`"
          class="link"
        >
          {{ note.invoice.number }}
        </NuxtLink>
      </dd>
    </div>
    <div>
      <dt>Issue date</dt>
      <dd>{{ formatDate(note.issue_date) }}</dd>
    </div>
  </dl>
  <h2>Reason</h2>
  <p class="reason">
    {{ note.reason }}
  </p>

  <div class="parties">
    <InvoiceParty
      heading="Seller"
      :party="note.seller"
    />
    <InvoiceParty
      heading="Buyer"
      :party="note.buyer"
    />
  </div>

  <section>
    <h2 id="lines-heading">
      Credited lines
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
              Invoice line
            </th>
            <th scope="col">
              Description
            </th>
            <th
              scope="col"
              class="number"
            >
              Credited
            </th>
            <th scope="col">
              Goods came back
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
            v-for="line in note.lines"
            :key="line.original_line"
          >
            <td>{{ line.original_line }}</td>
            <th
              scope="row"
              class="description"
            >
              {{ line.description }}
            </th>
            <td class="amount number">
              {{ line.credits === 'amount' ? 'Amount only' : `${formatQuantity(line.quantity)} ${line.unit_code}` }}
            </td>
            <td>{{ goodsOf(line) }}</td>
            <td class="amount number">
              {{ formatMoney(line.taxable) }}
            </td>
            <td>{{ line.tax_name }}</td>
            <td class="amount number">
              {{ formatMoney(line.tax) }}
            </td>
            <td class="amount number">
              {{ formatMoney(line.total) }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <section>
    <h2>Total</h2>
    <InvoiceTotals
      :totals="note"
      final-label="Total credited"
      :shows-rounding="Number(note.rounding) !== 0"
    />
  </section>

  <section aria-labelledby="note-cancellation-heading">
    <h2
      id="note-cancellation-heading"
      ref="heading"
      tabindex="-1"
    >
      Cancellation
    </h2>
    <p role="status">
      {{ message }}
    </p>
    <template v-if="note.cancelled_at">
      <p>This credit note was cancelled on {{ formatDateTime(note.cancelled_at) }}, so it no longer counts.</p>
      <p class="reason">
        Reason: {{ note.cancel_reason }}
      </p>
    </template>
    <template v-else>
      <p>It can be cancelled in this app, because LHDN does not have it yet.</p>
      <button
        type="button"
        @click="isCancelling = true"
      >
        Cancel credit note
      </button>
    </template>
    <CancelCreditNoteDialog
      v-if="isCancelling"
      :note="note"
      @cancelled="onCancelled"
      @close="isCancelling = false"
    />
  </section>
</template>

<style scoped src="~/assets/list-page.css"></style>

<style scoped>
.details {
  max-width: 28rem;
}

.details > div {
  display: flex;
  gap: 1rem;
  align-items: center;
  justify-content: space-between;
  padding: 0.25rem 0;
}

.details dd {
  margin: 0;
  text-align: right;
  overflow-wrap: anywhere;
}

/* Keeps the line breaks that the user typed. */
.reason {
  white-space: pre-line;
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

.number {
  text-align: right;
}

@media (min-width: 768px) {
  .parties {
    grid-template-columns: 1fr 1fr;
  }
}
</style>
