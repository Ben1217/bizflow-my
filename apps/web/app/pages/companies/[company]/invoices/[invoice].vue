<script setup lang="ts">
// Also serves /invoices/new. With a page of its own, the first save would replace the editor and lose the focus.
definePageMeta({ key: 'invoice' })

const NEW = 'new'

const route = useRoute()
const paths = useCompanyPaths()

const opened = ref({ id: String(route.params.invoice), key: 0 })
// Known once the loader finds, or the user makes, an issued invoice.
const issuedNumber = ref<string | null>(null)
const title = computed(() => {
  if (issuedNumber.value) {
    return `Invoice ${issuedNumber.value}`
  }
  return route.params.invoice === NEW ? 'New invoice' : 'Draft invoice'
})
let justCreated: string | undefined

useSeoMeta({ title: () => `${title.value} - InvoiceDesk` })

watch(() => route.params.invoice, (id) => {
  if (id === justCreated) {
    justCreated = undefined
    return
  }
  // Empty while the user leaves for another page.
  if (id) {
    issuedNumber.value = null
    opened.value = { id: String(id), key: opened.value.key + 1 }
  }
})

async function showAddressOf(id: string) {
  justCreated = id
  await navigateTo(`${paths.page}/invoices/${id}`, { replace: true })
}
</script>

<template>
  <section>
    <h1>{{ title }}</h1>
    <InvoiceLoader
      :id="opened.id === NEW ? null : opened.id"
      :key="opened.key"
      @created="showAddressOf"
      @issued="number => issuedNumber = number"
    />
  </section>
</template>
