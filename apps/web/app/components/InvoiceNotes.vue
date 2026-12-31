<script setup lang="ts">
import type { ListedNote } from '~/composables/useInvoiceForm'
import type { NoteNoun } from '~/composables/useNote'

const { noun, notes = [] } = defineProps<{
  noun: NoteNoun
  invoiceId: string
  notes?: ListedNote[]
  canCreate: boolean
  // What this kind of note does.
  explanation: string
  // Why there cannot be another one, if the user should know.
  closedReason?: string
}>()

const folder = documentFolder(noun)
const folderUrl = `${useCompanyPaths().page}/${folder}`
const headingId = `${folder}-heading`
const heading = computed(() => `${noun.charAt(0).toUpperCase()}${noun.slice(1)}s`)
</script>

<template>
  <section
    v-if="canCreate || notes.length > 0"
    :aria-labelledby="headingId"
  >
    <h2 :id="headingId">
      {{ heading }}
    </h2>
    <p v-if="canCreate">
      {{ explanation }}
    </p>
    <p v-if="canCreate">
      <NuxtLink
        :to="{ path: `${folderUrl}/new`, query: { invoice: invoiceId } }"
        class="link"
      >
        Create {{ noun }}
      </NuxtLink>
    </p>
    <p v-else-if="closedReason">
      {{ closedReason }}
    </p>
    <!-- Can get the focus, so that the arrow keys can scroll it on a small screen. -->
    <div
      v-if="notes.length > 0"
      class="table-frame"
      role="region"
      :aria-labelledby="headingId"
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
            v-for="note in notes"
            :key="note.id"
            :class="{ cancelled: note.status === 'cancelled' }"
          >
            <th
              scope="row"
              class="amount"
            >
              <NuxtLink
                :to="`${folderUrl}/${note.id}`"
                class="link"
              >
                {{ note.number }}
              </NuxtLink>
            </th>
            <td class="status">
              {{ noteStatusLabel(note.status) }}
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
