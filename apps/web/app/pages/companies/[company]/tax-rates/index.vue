<script setup lang="ts">
import type { TaxRateFields } from '~/components/TaxRateForm.vue'

type TaxRate = TaxRateFields & { id: string, tax_type_code: string }

const paths = useCompanyPaths()
const { list, error, isLoading, refresh } = usePagedList<TaxRate>(`${paths.api}/tax-rates`)
const { requestError, isPending, send } = useRecordRequests('tax rate')

async function remove(rate: TaxRate) {
  if (window.confirm(`Delete the tax rate "${rate.name}"?`)
    && await send(`${paths.api}/tax-rates/${rate.id}`, 'DELETE')) {
    await refresh()
  }
}

useSeoMeta({ title: 'Tax rates - InvoiceDesk' })
</script>

<template>
  <section>
    <h1>Tax rates</h1>
    <NuxtLink
      :to="`${paths.page}/tax-rates/new`"
      class="link"
    >
      Add tax rate
    </NuxtLink>
    <p
      v-if="requestError"
      role="alert"
      class="request-error"
    >
      {{ requestError }}
    </p>
    <div v-if="error">
      <p role="alert">
        The tax rates could not be loaded.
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
    <p v-else-if="list.data.length === 0">
      There are no tax rates yet.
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
                Name
              </th>
              <th scope="col">
                Tax type
              </th>
              <th scope="col">
                Percentage
              </th>
              <th scope="col">
                Exempt
              </th>
              <th scope="col">
                Actions
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="rate in list.data"
              :key="rate.id"
            >
              <td>{{ rate.name }}</td>
              <td>{{ taxTypeLabel(rate.tax_type_code) }} ({{ rate.tax_type_code }})</td>
              <td>{{ rate.percentage }}%</td>
              <td>{{ rate.is_exempt ? `Yes: ${rate.exemption_reason}` : 'No' }}</td>
              <td class="actions">
                <NuxtLink
                  :to="`${paths.page}/tax-rates/${rate.id}`"
                  :aria-label="`Edit ${rate.name}`"
                  class="link"
                >
                  Edit
                </NuxtLink>
                <button
                  type="button"
                  :disabled="isPending"
                  :aria-label="`Delete ${rate.name}`"
                  @click="remove(rate)"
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
