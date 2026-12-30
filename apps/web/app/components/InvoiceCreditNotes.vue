<script setup lang="ts">
import type { Invoice } from '~/composables/useInvoiceForm'

const { invoice } = defineProps<{ invoice: Invoice }>()

const paths = useCompanyPaths()

const canCredit = computed(() => hasCreditLeft(invoice))
const hasNotes = computed(() => (invoice.credit_notes?.length ?? 0) > 0)
</script>

<template>
  <section
    v-if="canCredit || hasNotes"
    aria-labelledby="credit-notes-heading"
  >
    <h2 id="credit-notes-heading">
      Credit notes
    </h2>
    <p v-if="canCredit">
      A credit note lowers what the customer owes, and this invoice stays as it is.
    </p>
    <p v-if="canCredit">
      <NuxtLink
        :to="{ path: `${paths.page}/credit-notes/new`, query: { invoice: invoice.id } }"
        class="link"
      >
        Create credit note
      </NuxtLink>
    </p>
    <p v-else-if="invoice.status === 'valid' && !invoice.cancellation?.requested_at">
      Everything on this invoice is credited.
    </p>
    <!-- Can get the focus, so that the arrow keys can scroll it on a small screen. -->
    <div
      v-if="hasNotes"
      class="table-frame"
      role="region"
      aria-labelledby="credit-notes-heading"
      tabindex="0"
    >
      <table>
        <thead>
          <tr>
            <th scope="col">
              Number
            </th>
            <th scope="col">
              Status
            </th>
            <th scope="col">
              Date
            </th>
            <th
              scope="col"
              class="number"
            >
              Amount (RM)
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="note in invoice.credit_notes"
            :key="note.id"
            :class="{ cancelled: note.status === 'cancelled' }"
          >
            <th
              scope="row"
              class="amount"
            >
              <NuxtLink
                :to="`${paths.page}/credit-notes/${note.id}`"
                class="link"
              >
                {{ note.number }}
              </NuxtLink>
            </th>
            <td class="status">
              {{ creditNoteStatusLabel(note.status) }}
            </td>
            <td class="amount">
              {{ formatDate(note.issue_date) }}
            </td>
            <td class="amount number">
              {{ formatMoney(note.total_payable) }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>

<style scoped src="~/assets/list-page.css"></style>

<style scoped>
tbody th {
  font-weight: inherit;
}

.number {
  text-align: right;
}

/* Next to the number and with whole words, so that a phone shows it without scrolling. */
.status {
  min-width: 8rem;
  overflow-wrap: normal;
}

/* The Status column says it too, so the line is not the only sign. */
.cancelled .number {
  text-decoration: line-through;
}
</style>
