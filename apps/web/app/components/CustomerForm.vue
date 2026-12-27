<script setup lang="ts">
// Lengths match the server rules, which have the final say.
const contactFields = [
  { name: 'sst_number', label: 'SST number', maxlength: 35 },
  { name: 'phone', label: 'Phone', maxlength: 20, type: 'tel' },
  { name: 'email', label: 'Email', maxlength: 320, type: 'email' },
  { name: 'address_line_1', label: 'Address line 1', maxlength: 150 },
  { name: 'address_line_2', label: 'Address line 2', maxlength: 150 },
  { name: 'address_line_3', label: 'Address line 3', maxlength: 150 },
  { name: 'postcode', label: 'Postcode', maxlength: 50 },
  { name: 'city', label: 'City', maxlength: 50 },
  { name: 'state', label: 'State', maxlength: 50 },
  { name: 'country_code', label: 'Country code', maxlength: 3, hint: 'Three capital letters, for example MYS' },
] as const satisfies readonly {
  name: string
  label: string
  maxlength: number
  type?: 'tel' | 'email'
  hint?: string
}[]

const idTypes = [
  { value: 'BRN', label: 'Business registration number' },
  { value: 'NRIC', label: 'MyKad (NRIC)' },
  { value: 'PASSPORT', label: 'Passport' },
  { value: 'ARMY', label: 'MyTentera (army)' },
]

type ContactFieldName = typeof contactFields[number]['name']

export interface CustomerFields extends Record<ContactFieldName, string | null> {
  name: string
  tin: string | null
  id_type: string | null
  id_value: string | null
  is_general_public: boolean
}

/** A customer from the server, with what is known about its TIN. */
export interface SavedCustomer extends CustomerFields {
  id: string
  tin_status: TinStatus
  tin_checked_at: string | null
  tin_advice: string | null
  // Why LHDN cannot be asked, or null when it can.
  tin_check_obstacle: string | null
}

// What LHDN checks together.
const TIN_DETAILS = ['tin', 'id_type', 'id_value'] as const

const SAVED_MESSAGE = 'The customer is saved.'

// Without a customer the form creates a new one.
const { initial } = defineProps<{ initial?: SavedCustomer }>()

const paths = useCompanyPaths()
const listPath = `${paths.page}/customers`
const { fieldErrors, requestError, isPending, request } = useRecordRequests('customer')
const tinCheck = useRecordRequests('TIN')

// Changes when the form is saved or the TIN is checked.
const saved = ref(initial)
// A new customer gets its own page when the check did not succeed. That page says that it is saved, and why the check failed.
const justCreated = useState<{ problem: string } | null>('customer-just-created', () => null)
const tinMessage = ref(justCreated.value ? SAVED_MESSAGE : '')
const tinProblem = ref(justCreated.value?.problem ?? '')
justCreated.value = null

const contact = Object.fromEntries(
  contactFields.map(({ name }) => [name, initial?.[name] ?? null]),
) as Record<ContactFieldName, string | null>

// Only the fields of the form, because the server refuses others such as the record ID.
const form = reactive<CustomerFields>({
  name: initial?.name ?? '',
  tin: initial?.tin ?? null,
  id_type: initial?.id_type ?? null,
  id_value: initial?.id_value ?? null,
  is_general_public: initial?.is_general_public ?? false,
  ...contact,
})

const customerUrl = (id: string) => `${paths.api}/customers/${encodeURIComponent(id)}`

const hasOtherTin = (one: CustomerFields, other?: CustomerFields) =>
  TIN_DETAILS.some(name => (one[name] || null) !== (other?.[name] || null))
const isTinChanged = computed(() => hasOtherTin(form, saved.value))

/** The customer stays saved whatever comes out of this. */
async function checkTin(id: string) {
  tinMessage.value = ''
  tinProblem.value = ''
  const response = await tinCheck.request<{ data: SavedCustomer }>(`${customerUrl(id)}/check-tin`, 'POST', undefined, { action: 'checked' })
  if (response?.body) {
    saved.value = response.body.data
  }
  else {
    tinProblem.value = tinCheck.fieldErrors.value.tin?.join(' ') ?? tinCheck.requestError.value
  }
  return saved.value?.tin_status
}

async function checkAgain() {
  if (saved.value) {
    await checkTin(saved.value.id)
    tinMessage.value = tinProblem.value ? '' : 'LHDN has answered.'
  }
}

async function save() {
  const before = saved.value
  const response = await request<{ data: SavedCustomer }>(
    before ? customerUrl(before.id) : `${paths.api}/customers`, before ? 'PUT' : 'POST', { ...form },
  )
  if (!response?.body) {
    return
  }

  const customer = response.body.data
  saved.value = customer
  // Only for new details, because LHDN does not want the same question again and again.
  const needsCheck = customer.tin_check_obstacle === null && hasOtherTin(customer, before)
  if (!needsCheck || await checkTin(customer.id) === 'valid') {
    await navigateTo(listPath)
    return
  }

  tinMessage.value = SAVED_MESSAGE
  if (!before) {
    justCreated.value = { problem: tinProblem.value }
    await navigateTo(`${listPath}/${encodeURIComponent(customer.id)}`)
  }
}
</script>

<template>
  <RecordForm
    :is-pending="isPending || tinCheck.isPending.value"
    :request-error="requestError"
    :cancel-to="listPath"
    @submit="save"
  >
    <FormField
      v-model="form.name"
      name="name"
      label="Name"
      required
      :maxlength="300"
      :errors="fieldErrors.name"
    />
    <FormField
      v-model="form.is_general_public"
      name="is_general_public"
      label="General public"
      type="checkbox"
      :errors="fieldErrors.is_general_public"
    />
    <FormField
      v-model="form.tin"
      name="tin"
      label="TIN"
      :maxlength="14"
      :errors="fieldErrors.tin"
    />
    <FormField
      v-model="form.id_type"
      name="id_type"
      label="ID type"
      type="select"
      :options="idTypes"
      :errors="fieldErrors.id_type"
    />
    <FormField
      v-model="form.id_value"
      name="id_value"
      label="ID value"
      :maxlength="20"
      :errors="fieldErrors.id_value"
    />
    <CustomerTinCheck
      v-if="saved && !saved.is_general_public"
      :customer="saved"
      :is-changed="isTinChanged"
      :is-pending="isPending || tinCheck.isPending.value"
      :problem="tinProblem"
      :message="tinMessage"
      @check="checkAgain"
    />
    <FormField
      v-for="contactField in contactFields"
      :key="contactField.name"
      v-model="form[contactField.name]"
      v-bind="contactField"
      :errors="fieldErrors[contactField.name]"
    />
  </RecordForm>
</template>
