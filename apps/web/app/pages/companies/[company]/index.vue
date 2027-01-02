<script setup lang="ts">
import type { MonthFigures } from '~/components/MonthlyChart.vue'

interface Total {
  amount: string
  invoices: number
}

/** The same counts as in apps/api/app/Invoicing/Dashboard.php, each under its filter of the invoice list. */
interface DashboardFigures {
  owed: Total
  overdue: Total
  months: MonthFigures[]
  needs_you: Record<'needs_attention' | 'rejected' | 'invalid' | 'draft', number>
  // LHDN refused them, and there is no list of notes to link to.
  refused_notes: { total: number, latest: RefusedNote[] }
  latest_invoices: InvoiceRow[]
}

interface RefusedNote {
  id: string
  type: 'credit_note' | 'debit_note'
  number: string
  status: 'rejected' | 'invalid'
}

const NOTHING = '0.00'

const paths = useCompanyPaths()
const { data, error, refresh } = useFetch<{ data: DashboardFigures }>(`${paths.api}/dashboard`)
const figures = computed(() => data.value?.data)

const tiles = computed(() => {
  if (!figures.value) {
    return []
  }
  const { owed, overdue, months } = figures.value
  const thisMonth = months.at(-1)
  return [
    { label: 'Owed to you', amount: owed.amount, hint: owed.invoices ? `On ${countOf(owed.invoices)}` : 'Nothing is open' },
    { label: 'Overdue', amount: overdue.amount, hint: overdue.invoices ? `On ${countOf(overdue.invoices)}` : 'Nothing is overdue' },
    { label: 'Sales this month', amount: thisMonth?.sales ?? NOTHING, hint: 'Before tax, with credit and debit notes' },
    { label: 'Received this month', amount: thisMonth?.received ?? NOTHING, hint: 'By payment date' },
  ]
})

const tasks = computed(() => {
  const counts = figures.value?.needs_you
  return counts
    ? ([
        { status: 'needs_attention', count: counts.needs_attention, text: 'Needs attention' },
        { status: 'rejected', count: counts.rejected, text: 'Rejected by LHDN' },
        { status: 'invalid', count: counts.invalid, text: 'Invalid at LHDN' },
        { status: 'draft', count: counts.draft, text: 'Not issued yet' },
      ].filter(({ count }) => count > 0))
    : []
})

const noteTasks = computed(() => (figures.value?.refused_notes.latest ?? []).map(({ id, type, number, status }) => {
  const isCredit = type === 'credit_note'
  return {
    id,
    url: `${paths.page}/${documentFolder(isCredit ? 'credit note' : 'debit note')}/${id}`,
    text: `${isCredit ? 'Credit note' : 'Debit note'} ${number}: ${status === 'rejected' ? 'rejected by LHDN' : 'invalid at LHDN'}`,
  }
}))
const hiddenNotes = computed(() => (figures.value?.refused_notes.total ?? 0) - noteTasks.value.length)

const hasMonthFigures = computed(() => figures.value?.months.some(({ sales, received }) => sales !== NOTHING || received !== NOTHING))

function countOf(invoices: number) {
  return `${invoices} ${invoices === 1 ? 'invoice' : 'invoices'}`
}

useSeoMeta({ title: 'Dashboard - InvoiceDesk' })
</script>

<template>
  <section>
    <h1>Dashboard</h1>
    <div v-if="error">
      <p role="alert">
        The dashboard could not be loaded.
      </p>
      <button
        type="button"
        @click="refresh()"
      >
        Try again
      </button>
    </div>
    <p
      v-else-if="!figures"
      aria-live="polite"
    >
      Loading…
    </p>
    <template v-else-if="figures.latest_invoices.length === 0">
      <p>There are no invoices yet. Your sales, payments and open amounts will show here once you issue the first one.</p>
      <NuxtLink
        :to="`${paths.page}/invoices/new`"
        class="link"
      >
        Add invoice
      </NuxtLink>
    </template>
    <template v-else>
      <dl class="tiles">
        <div
          v-for="tile in tiles"
          :key="tile.label"
          class="tile"
        >
          <dt>{{ tile.label }}</dt>
          <dd class="tile-amount">
            RM {{ formatMoney(tile.amount) }}
          </dd>
          <dd class="hint">
            {{ tile.hint }}
          </dd>
        </div>
      </dl>

      <h2>Needs you</h2>
      <p v-if="tasks.length === 0 && noteTasks.length === 0">
        Nothing needs you right now.
      </p>
      <ul
        v-else
        class="tasks"
      >
        <li
          v-for="task in tasks"
          :key="task.status"
        >
          <NuxtLink
            :to="`${paths.page}/invoices?status=${task.status}`"
            class="link"
          >
            {{ task.text }}: {{ countOf(task.count) }}
          </NuxtLink>
        </li>
        <li
          v-for="note in noteTasks"
          :key="note.id"
        >
          <NuxtLink
            :to="note.url"
            class="link"
          >
            {{ note.text }}
          </NuxtLink>
        </li>
        <li v-if="hiddenNotes > 0">
          Refused notes that are not shown here: {{ hiddenNotes }}. Each one is also named on its invoice.
        </li>
      </ul>

      <h2>Sales and payments</h2>
      <p v-if="!hasMonthFigures">
        There are no sales or payments in the last {{ figures.months.length }} months.
      </p>
      <template v-else>
        <MonthlyChart :months="figures.months" />
        <div class="table-frame">
          <table>
            <caption class="hint">
              The same amounts as in the chart. Sales are before tax, with credit and debit notes.
            </caption>
            <thead>
              <tr>
                <th scope="col">
                  Month
                </th>
                <th
                  scope="col"
                  class="number"
                >
                  Sales (RM)
                </th>
                <th
                  scope="col"
                  class="number"
                >
                  Received (RM)
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="month in figures.months"
                :key="month.month"
              >
                <th
                  scope="row"
                  class="whole"
                >
                  {{ formatMonth(month.month, 'numeric') }}
                </th>
                <td class="amount number">
                  {{ formatMoney(month.sales) }}
                </td>
                <td class="amount number">
                  {{ formatMoney(month.received) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>

      <h2>Latest invoices</h2>
      <div class="table-frame">
        <table>
          <thead>
            <tr>
              <th scope="col">
                Number
              </th>
              <th scope="col">
                Customer
              </th>
              <th scope="col">
                Status
              </th>
              <th
                scope="col"
                class="number"
              >
                Total (RM)
              </th>
              <th scope="col">
                Payment
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="invoice in figures.latest_invoices"
              :key="invoice.id"
            >
              <td class="amount">
                <NuxtLink
                  :to="`${paths.page}/invoices/${invoice.id}`"
                  :aria-label="`Open ${invoiceName(invoice)}`"
                  class="link"
                >
                  {{ invoice.number ?? 'Draft' }}
                </NuxtLink>
              </td>
              <td>{{ invoice.customer_name ?? '–' }}</td>
              <td class="whole">
                {{ invoiceStatusLabel(invoice.status) }}
              </td>
              <td class="amount number">
                {{ formatMoney(invoice.total_payable) }}
              </td>
              <td>{{ invoice.payment_status ? paymentStatusLabel(invoice.payment_status) : '–' }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <NuxtLink
        :to="`${paths.page}/invoices`"
        class="link"
      >
        All invoices
      </NuxtLink>
    </template>
  </section>
</template>

<style scoped src="~/assets/list-page.css"></style>

<style scoped>
.tiles {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr));
  gap: 1rem;
  margin: 0;
}

.tile {
  padding: 1rem;
  border: 1px solid #d1d5db;
  border-radius: 0.375rem;
  background: #fff;
}

.tile dd {
  margin: 0.25rem 0 0;
}

.tile .tile-amount {
  font-size: 1.5rem;
  font-weight: 600;
  overflow-wrap: anywhere;
}

.hint {
  color: #4b5563;
  font-size: 0.875rem;
}

caption {
  padding: 0.5rem 0.75rem;
  text-align: left;
}

.tasks {
  margin: 0;
  padding: 0;
  list-style: none;
}

th[scope='row'] {
  font-weight: 400;
}

/* Or a phone would split the word itself. */
.whole {
  white-space: nowrap;
}

.number {
  font-variant-numeric: tabular-nums;
  text-align: right;
}
</style>
