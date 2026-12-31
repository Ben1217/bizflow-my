<script setup lang="ts">
import type { DebitNote } from '~/composables/useNote'

const HTTP_NOT_FOUND = 404

const id = String(useRoute().params.debitNote)
const { data, error, refresh } = useFetch<{ data: DebitNote }>(`${useCompanyPaths().api}/debit-notes/${encodeURIComponent(id)}`)

// After it was sent, checked or cancelled here, and while the page refreshes itself.
const updated = shallowRef<DebitNote>()
const note = computed(() => updated.value ?? data.value?.data)
const { isWaiting, startFast } = useInvoiceRefresh(note, changed => updated.value = changed, 'debit note')
const title = computed(() => note.value ? `Debit note ${note.value.number}` : 'Debit note')

const justIssued = useJustIssuedNote()
const isNew = justIssued.value === id
justIssued.value = ''

useSeoMeta({ title: () => `${title.value} - InvoiceDesk` })
</script>

<template>
  <section>
    <h1>{{ title }}</h1>
    <p
      v-if="isNew"
      role="status"
    >
      The debit note was issued.
      <template v-if="isWaiting">
        The app sends it to LHDN, and this page shows the result by itself.
      </template>
    </p>
    <p v-if="error?.status === HTTP_NOT_FOUND">
      Debit note not found.
    </p>
    <div v-else-if="error">
      <p role="alert">
        The debit note could not be loaded.
      </p>
      <button
        type="button"
        @click="refresh()"
      >
        Try again
      </button>
    </div>
    <p
      v-else-if="!note"
      aria-live="polite"
    >
      Loading…
    </p>
    <NoteDetails
      v-else
      noun="debit note"
      lines-heading="Debited lines"
      final-label="Total debited"
      :note="note"
      @updated="changed => updated = changed"
      @sent="startFast"
    />
  </section>
</template>

<style scoped src="~/assets/list-page.css"></style>
