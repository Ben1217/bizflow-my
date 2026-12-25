<script setup lang="ts">
interface Movement {
  id: string
  reason: string
  quantity: string
  level_after: string
  note: string | null
  user: string | null
  created_at: string
}

const { productId, unitCode, tracksStock } = defineProps<{
  productId: string
  unitCode: string
  tracksStock: boolean
}>()

const { list, error, isLoading, refresh } = usePagedList<Movement, { stock_level: string }>(
  `${useCompanyPaths().api}/products/${encodeURIComponent(productId)}/stock-movements`,
)

// The history stays visible after tracking is switched off, because it still stops the product from being deleted.
const isVisible = computed(() => tracksStock || error.value !== undefined || (list.value?.data.length ?? 0) > 0)

function signed(quantity: string) {
  const text = formatQuantity(quantity)
  return text === '0' || text.startsWith('-') ? text : `+${text}`
}
</script>

<template>
  <section v-if="isVisible">
    <h2>Stock history</h2>
    <div v-if="error">
      <p role="alert">
        The stock history could not be loaded.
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
    <template v-else>
      <p>Current level: {{ formatQuantity(list.stock_level) }} (unit code {{ unitCode }})</p>
      <p v-if="list.data.length === 0">
        No stock changes yet.
      </p>
      <div
        v-else
        class="table-frame"
        :aria-busy="isLoading"
      >
        <table>
          <thead>
            <tr>
              <th scope="col">
                Time
              </th>
              <th scope="col">
                Reason
              </th>
              <th scope="col">
                Change
              </th>
              <th scope="col">
                Level after
              </th>
              <th scope="col">
                Note
              </th>
              <th scope="col">
                By
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="movement in list.data"
              :key="movement.id"
            >
              <td><time :datetime="movement.created_at">{{ formatDateTime(movement.created_at) }}</time></td>
              <td>{{ stockReasonLabel(movement.reason) }}</td>
              <td>{{ signed(movement.quantity) }}</td>
              <td>{{ formatQuantity(movement.level_after) }}</td>
              <td>{{ movement.note ?? '–' }}</td>
              <td>{{ movement.user ?? '–' }}</td>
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
