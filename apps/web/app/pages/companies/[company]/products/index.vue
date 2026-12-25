<script setup lang="ts">
interface Product {
  id: string
  sku: string
  name: string
  unit_code: string
  // Text, because a JavaScript number can lose decimals.
  unit_price: string
  default_tax_rate: string
  track_stock: boolean
}

const paths = useCompanyPaths()
const route = useRoute()
const { list, error, isLoading, refresh } = usePagedList<Product>(`${paths.api}/products`, ['search'])
const { requestError, isPending, send } = useRecordRequests('product')

async function remove(product: Product) {
  if (window.confirm(`Delete the product "${product.name}"?`)
    && await send(`${paths.api}/products/${product.id}`, 'DELETE')) {
    await refresh()
  }
}

useSeoMeta({ title: 'Products - InvoiceDesk' })
</script>

<template>
  <section>
    <h1>Products</h1>
    <NuxtLink
      :to="`${paths.page}/products/new`"
      class="link"
    >
      Add product
    </NuxtLink>
    <SearchField label="Search by SKU or name" />
    <p
      v-if="requestError"
      role="alert"
      class="request-error"
    >
      {{ requestError }}
    </p>
    <div v-if="error">
      <p role="alert">
        The products could not be loaded.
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
      {{ route.query.search ? 'No product matches this search.' : 'There are no products yet.' }}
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
                Unit
              </th>
              <th scope="col">
                Unit price (RM)
              </th>
              <th scope="col">
                Default tax rate
              </th>
              <th scope="col">
                Track stock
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
              <td>{{ product.name }}</td>
              <td>{{ product.unit_code }}</td>
              <td class="amount">
                {{ product.unit_price }}
              </td>
              <td>{{ product.default_tax_rate }}</td>
              <td>{{ product.track_stock ? 'Yes' : 'No' }}</td>
              <td class="actions">
                <NuxtLink
                  :to="`${paths.page}/products/${product.id}`"
                  :aria-label="`Edit ${product.name}`"
                  class="link"
                >
                  Edit
                </NuxtLink>
                <button
                  type="button"
                  :disabled="isPending"
                  :aria-label="`Delete ${product.name}`"
                  @click="remove(product)"
                >
                  Delete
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
