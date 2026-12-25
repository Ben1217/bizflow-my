<script setup lang="ts">
interface Customer {
  id: string
  name: string
  tin: string | null
  tin_status: 'not_checked'
  phone: string | null
  email: string | null
  is_general_public: boolean
}

// The check with LHDN arrives in M3 and brings more statuses.
const tinStatusLabels: Record<Customer['tin_status'], string> = { not_checked: 'Not checked' }

const paths = useCompanyPaths()
const route = useRoute()
const { list, error, isLoading, refresh } = usePagedList<Customer>(`${paths.api}/customers`, ['search'])
const { requestError, isPending, send } = useRecordRequests('customer')

async function remove(customer: Customer) {
  if (window.confirm(`Delete the customer "${customer.name}"?`)
    && await send(`${paths.api}/customers/${customer.id}`, 'DELETE')) {
    await refresh()
  }
}

useSeoMeta({ title: 'Customers - InvoiceDesk' })
</script>

<template>
  <section>
    <h1>Customers</h1>
    <NuxtLink
      :to="`${paths.page}/customers/new`"
      class="link"
    >
      Add customer
    </NuxtLink>
    <SearchField label="Search by name, TIN, phone or email" />
    <p
      v-if="requestError"
      role="alert"
      class="request-error"
    >
      {{ requestError }}
    </p>
    <div v-if="error">
      <p role="alert">
        The customers could not be loaded.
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
      {{ route.query.search ? 'No customer matches this search.' : 'There are no customers yet.' }}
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
                TIN
              </th>
              <th scope="col">
                TIN status
              </th>
              <th scope="col">
                Phone
              </th>
              <th scope="col">
                Email
              </th>
              <th scope="col">
                Actions
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="customer in list.data"
              :key="customer.id"
            >
              <td>{{ customer.name }}{{ customer.is_general_public ? ' (general public)' : '' }}</td>
              <td>{{ customer.tin }}</td>
              <td>{{ tinStatusLabels[customer.tin_status] }}</td>
              <td>{{ customer.phone }}</td>
              <td>{{ customer.email }}</td>
              <td class="actions">
                <NuxtLink
                  :to="`${paths.page}/customers/${customer.id}`"
                  :aria-label="`Edit ${customer.name}`"
                  class="link"
                >
                  Edit
                </NuxtLink>
                <button
                  type="button"
                  :disabled="isPending"
                  :aria-label="`Delete ${customer.name}`"
                  @click="remove(customer)"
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
