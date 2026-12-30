<script setup lang="ts">
import type { CreditNote } from '~/composables/useCreditNote'

const HTTP_NOT_FOUND = 404

const id = String(useRoute().params.creditNote)
const { data, error, refresh } = useFetch<{ data: CreditNote }>(`${useCompanyPaths().api}/credit-notes/${encodeURIComponent(id)}`)

// After it was cancelled here.
const updated = shallowRef<CreditNote>()
const note = computed(() => updated.value ?? data.value?.data)
const title = computed(() => note.value ? `Credit note ${note.value.number}` : 'Credit note')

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
      The credit note was issued.
    </p>
    <p v-if="error?.status === HTTP_NOT_FOUND">
      Credit note not found.
    </p>
    <div v-else-if="error">
      <p role="alert">
        The credit note could not be loaded.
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
    <CreditNoteDetails
      v-else
      :note="note"
      @updated="changed => updated = changed"
    />
  </section>
</template>

<style scoped src="~/assets/list-page.css"></style>
