<script setup lang="ts">
import type { Invoice } from '~/composables/useInvoiceForm'

interface InvoiceRow {
  id: string
  // Empty until the invoice is issued.
  number: string | null
  status: InvoiceStatus
  customer_name: string | null
  issue_date: string | null
  due_date: string | null
  total_payable: string
  updated_at: string
}

const paths = useCompanyPaths()
const route = useRoute()
const { list, error, isLoading, refresh } = usePagedList<InvoiceRow>(`${paths.api}/invoices`, ['status', 'search'])
const { requestError, isPending, request } = useRecordRequests('copy')

const emptyMessage = computed(() => {
  if (route.query.search) {
    return 'No invoice matches this search.'
  }
  return route.query.status ? 'There are no invoices with this status.' : 'There are no invoices yet.'
})

const statusLabel = (invoice: InvoiceRow) => invoiceStatuses.find(({ value }) => value === invoice.status)?.label

/** Tells a screen reader which invoice a link or button belongs to. */
function nameOf({ number, customer_name: customer }: InvoiceRow) {
  return number ?? (customer ? `the draft for ${customer}` : 'the draft without a customer')
}

async function duplicate(invoice: InvoiceRow) {
  // A double click arrives before the button is disabled.
  if (isPending.value) {
    return
  }
  const url = `${paths.api}/invoices/${encodeURIComponent(invoice.id)}/duplicate`
  const response = await request<{ data: Invoice }>(url, 'POST')

  if (response?.body) {
    await navigateTo(`${paths.page}/invoices/${response.body.data.id}`)
  }
}

useSeoMeta({ title: 'Invoices - InvoiceDesk' })
</script>

<template>
  <section>
    <h1>Invoices</h1>
    <NuxtLink
      :to="`${paths.page}/invoices/new`"
      class="link"
    >
      Add invoice
    </NuxtLink>
    <StatusTabs :options="invoiceStatuses" />
    <SearchField label="Search by number or customer" />
    <p
      v-if="requestError"
      role="alert"
      class="request-error"
    >
      {{ requestError }}
    </p>
    <div v-if="error">
      <p role="alert">
        The invoices could not be loaded.
      </p>
      <button
        type="button"
        @click="refresh()"
      >
        Try again
      </button>
    </div>
    <p
      v-else-if="!list"
      aria-live="polite"
    >
      Loading…
    </p>
    <p
      v-else-if="list.data.length === 0"
      aria-live="polite"
    >
      {{ emptyMessage }}
    </p>
    <template v-else>
      <div
        class="table-frame"
        :aria-busy="isLoading"
      >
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
              <th scope="col">
                Issue date
              </th>
              <th scope="col">
                Due date
              </th>
              <th scope="col">
                Total (RM)
              </th>
              <th scope="col">
                Last changed
              </th>
              <th scope="col">
                Actions
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="invoice in list.data"
              :key="invoice.id"
            >
              <td class="amount">
                {{ invoice.number ?? '–' }}
              </td>
              <td>{{ invoice.customer_name ?? '–' }}</td>
              <td>{{ statusLabel(invoice) }}</td>
              <td class="amount">
                {{ invoice.issue_date ? formatDate(invoice.issue_date) : '–' }}
              </td>
              <td class="amount">
                {{ invoice.due_date ? formatDate(invoice.due_date) : '–' }}
              </td>
              <td class="amount">
                {{ formatMoney(invoice.total_payable) }}
              </td>
              <td>{{ formatDateTime(invoice.updated_at) }}</td>
              <td class="actions">
                <NuxtLink
                  :to="`${paths.page}/invoices/${invoice.id}`"
                  :aria-label="`Open ${nameOf(invoice)}`"
                  class="link"
                >
                  Open
                </NuxtLink>
                <button
                  type="button"
                  :disabled="isPending"
                  :aria-label="`Duplicate ${nameOf(invoice)}`"
                  @click="duplicate(invoice)"
                >
                  Duplicate
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <ListPager
        :current-page="list.meta.current_page"
        :last-page="list.meta.last_page"
      />
    </template>
  </section>
</template>

<style scoped src="~/assets/list-page.css"></style>
