<script setup lang="ts">
import type { ProductFields } from '~/components/ProductForm.vue'

const HTTP_NOT_FOUND = 404

const paths = useCompanyPaths()
const id = String(useRoute().params.product)
const { data, error, refresh } = useFetch<{ data: ProductFields }>(
  `${paths.api}/products/${encodeURIComponent(id)}`,
)

useSeoMeta({ title: 'Edit product - InvoiceDesk' })
</script>

<template>
  <section>
    <h1>Edit product</h1>
    <p v-if="error?.status === HTTP_NOT_FOUND">
      Product not found.
    </p>
    <div v-else-if="error">
      <p role="alert">
        The product could not be loaded.
      </p>
      <button
        type="button"
        @click="refresh()"
      >
        Try again
      </button>
    </div>
    <p
      v-else-if="!data"
      aria-live="polite"
    >
      Loading…
    </p>
    <template v-else>
      <ProductForm
        :id="id"
        :initial="data.data"
      />
      <StockHistory
        :product-id="id"
        :unit-code="data.data.unit_code"
        :tracks-stock="data.data.track_stock"
      />
    </template>
  </section>
</template>

<style scoped>
button {
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}
</style>
