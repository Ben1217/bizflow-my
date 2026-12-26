<script setup lang="ts">
interface Connection { client_id_ending: string, last_verified_at: string }

const paths = useCompanyPaths()
const url = `${paths.api}/myinvois-connection`
const { data, error, status, refresh } = useFetch<{ data: Connection | null }>(url)
const { fieldErrors, requestError, isPending, request } = useRecordRequests('connection')

const isLoading = computed(() => status.value === 'idle' || status.value === 'pending')
const connection = computed(() => data.value?.data)
const isReplacing = ref(false)
const isDisconnecting = ref(false)
const message = ref('')

const emptyForm = () => ({ client_id: '', client_secret_1: '', client_secret_2: '' })
const form = ref(emptyForm())

function showForm(show: boolean) {
  // Also forgets the secrets that were typed.
  form.value = emptyForm()
  fieldErrors.value = {}
  requestError.value = ''
  message.value = ''
  isReplacing.value = show
}

async function save() {
  const response = await request<{ data: Connection }>(url, 'PUT', form.value)
  if (response?.body) {
    data.value = response.body
    showForm(false)
    message.value = 'Connected to MyInvois.'
  }
}

function onDisconnected() {
  data.value = { data: null }
  showForm(false)
  message.value = 'Disconnected from MyInvois.'
}

useSeoMeta({ title: 'MyInvois - InvoiceDesk' })
</script>

<template>
  <section>
    <h1>MyInvois</h1>
    <p
      v-if="isLoading"
      aria-live="polite"
    >
      Loading…
    </p>
    <div v-else-if="error">
      <p role="alert">
        The connection could not be loaded.
      </p>
      <button
        type="button"
        @click="refresh()"
      >
        Try again
      </button>
    </div>
    <template v-else>
      <p role="status">
        {{ message }}
      </p>
      <template v-if="connection && !isReplacing">
        <p>This company is connected to LHDN with the client ID that ends in {{ connection.client_id_ending }}.</p>
        <p>LHDN last accepted these details on {{ formatDateTime(connection.last_verified_at) }}.</p>
        <div class="actions">
          <button
            type="button"
            @click="showForm(true)"
          >
            Replace details
          </button>
          <button
            type="button"
            @click="isDisconnecting = true"
          >
            Disconnect…
          </button>
        </div>
      </template>
      <template v-else>
        <p v-if="!connection">
          Not connected. LHDN gives you these details when you register an ERP system in the MyInvois portal.
        </p>
        <RecordForm
          :is-pending="isPending"
          :request-error="requestError"
          :cancel-to="connection ? undefined : `${paths.page}/profile`"
          @submit="save"
          @cancel="showForm(false)"
        >
          <FormField
            v-model="form.client_id"
            name="client_id"
            label="Client ID"
            autocomplete="off"
            required
            :maxlength="100"
            :errors="fieldErrors.client_id"
          />
          <FormField
            v-model="form.client_secret_1"
            name="client_secret_1"
            label="Client secret 1"
            type="password"
            autocomplete="new-password"
            required
            :maxlength="500"
            hint="Stored encrypted, and never shown again"
            :errors="fieldErrors.client_secret_1"
          />
          <FormField
            v-model="form.client_secret_2"
            name="client_secret_2"
            label="Client secret 2"
            type="password"
            autocomplete="new-password"
            required
            :maxlength="500"
            hint="Used when LHDN refuses the first one"
            :errors="fieldErrors.client_secret_2"
          />
        </RecordForm>
      </template>
    </template>
    <DisconnectMyInvoisDialog
      v-if="isDisconnecting"
      @disconnected="onDisconnected"
      @close="isDisconnecting = false"
    />
  </section>
</template>

<style scoped>
.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 1rem;
}

button {
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}
</style>
