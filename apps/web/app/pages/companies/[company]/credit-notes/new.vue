<script setup lang="ts">
import type { Invoice } from '~/composables/useInvoiceForm'

const HTTP_NOT_FOUND = 404

const paths = useCompanyPaths()
const invoiceId = encodeURIComponent(String(useRoute().query.invoice ?? ''))
const { data, error, refresh } = useFetch<{ data: Invoice }>(`${paths.api}/invoices/${invoiceId}`, { immediate: invoiceId !== '' })

const invoice = computed(() => data.value?.data)

useSeoMeta({ title: 'New credit note - InvoiceDesk' })
</script>

<template>
  <section>
    <h1>New credit note</h1>
    <p v-if="!invoiceId || error?.status === HTTP_NOT_FOUND">
      Invoice not found.
    </p>
    <div v-else-if="error">
      <p role="alert">
        The invoice could not be loaded.
      </p>
      <button
        type="button"
        @click="refresh()"
      >
        Try again
      </button>
    </div>
    <p
      v-else-if="!invoice"
      aria-live="polite"
    >
      Loading…
    </p>
    <template v-else>
      <p>
        For invoice
        <NuxtLink
          :to="`${paths.page}/invoices/${invoice.id}`"
          class="link"
        >{{ invoice.number ?? 'draft' }}</NuxtLink>
        <template v-if="invoice.customer_name">
          to {{ invoice.customer_name }}
        </template>
      </p>
      <CreditNoteForm
        v-if="hasCreditLeft(invoice)"
        :invoice="invoice"
      />
      <p v-else>
        This invoice cannot have a credit note now. LHDN must have found it valid, and something on it must still be left to
        credit.
      </p>
    </template>
  </section>
</template>

<style scoped src="~/assets/list-page.css"></style>
