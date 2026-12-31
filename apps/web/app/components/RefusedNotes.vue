<script setup lang="ts">
import type { Invoice, ListedNote } from '~/composables/useInvoiceForm'
import type { NoteNoun } from '~/composables/useNote'

const { invoice } = defineProps<{ invoice: Invoice }>()

const pages = useCompanyPaths().page
const linksTo = (noun: NoteNoun, notes: ListedNote[] = []) => notes
  .filter(({ status }) => isRefusedNote(status))
  .map(({ id, number }) => ({ url: `${pages}/${documentFolder(noun)}/${id}`, text: `${noun} ${number}` }))
// The notes of a cancelled invoice no longer change what anybody owes.
const refused = computed(() => invoice.status === 'cancelled'
  ? []
  : [...linksTo('credit note', invoice.credit_notes), ...linksTo('debit note', invoice.debit_notes)])
</script>

<template>
  <ul
    v-if="refused.length > 0"
    class="refused-notes"
  >
    <li
      v-for="{ url, text } in refused"
      :key="url"
    >
      <strong>Needs attention:</strong> LHDN refused <NuxtLink
        :to="url"
        class="link"
      >{{ text }}</NuxtLink>, but it still counts on this invoice. Open it to see why, cancel it there, and then issue a new one.
    </li>
  </ul>
</template>

<style scoped src="~/assets/list-page.css"></style>

<style scoped>
.refused-notes {
  padding: 0;
  color: #92400e;
  list-style: none;
}
</style>
