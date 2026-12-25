<script setup lang="ts">
import type { StockedProduct } from '~/components/StockAdjustmentDialog.vue'

interface StockRow extends StockedProduct {
  sku: string
  reorder_level: string | null
}

const paths = useCompanyPaths()
const route = useRoute()
const { list, error, isLoading, refresh } = usePagedList<StockRow>(`${paths.api}/stock`, ['search'])

const selected = ref<StockRow>()
const savedMessage = ref('')

function openDialog(product: StockRow) {
  savedMessage.value = ''
  selected.value = product
}

async function showSaved(product: StockRow) {
  savedMessage.value = `The stock of ${product.name} was changed.`
  await refresh()
}

useSeoMeta({ title: 'Stock - InvoiceDesk' })
</script>

<template>
  <section>
    <h1>Stock</h1>
    <SearchField label="Search by SKU or name" />
    <p role="status">
      {{ savedMessage }}
    </p>
    <div v-if="error">
      <p role="alert">
        The stock could not be loaded.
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
      {{ route.query.search ? 'No product matches this search.' : 'No product tracks stock yet.' }}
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
                SKU
              </th>
              <th scope="col">
                Name
              </th>
              <th scope="col">
                Stock level
              </th>
              <th scope="col">
                Unit
              </th>
              <th scope="col">
                Reorder level
              </th>
              <th scope="col">
                Actions
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="product in list.data"
              :key="product.id"
            >
              <td>{{ product.sku }}</td>
              <td>
                <NuxtLink
                  :to="`${paths.page}/products/${product.id}`"
                  class="link"
                >
                  {{ product.name }}
                </NuxtLink>
              </td>
              <td>{{ formatQuantity(product.stock_level) }}</td>
              <td>{{ product.unit_code }}</td>
              <td>{{ product.reorder_level === null ? '–' : formatQuantity(product.reorder_level) }}</td>
              <td>
                <button
                  type="button"
                  :aria-label="`Adjust stock of ${product.name}`"
                  @click="openDialog(product)"
                >
                  Adjust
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
    <StockAdjustmentDialog
      v-if="selected"
      :product="selected"
      @saved="showSaved(selected)"
      @close="selected = undefined"
    />
  </section>
</template>

<style scoped src="~/assets/list-page.css"></style>
