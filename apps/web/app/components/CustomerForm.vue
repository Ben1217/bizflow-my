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

// With an ID the form changes that customer, without one it creates a new one.
const { id, initial } = defineProps<{ id?: string, initial?: CustomerFields }>()

const paths = useCompanyPaths()
const listPath = `${paths.page}/customers`
const { fieldErrors, requestError, isPending, send } = useRecordRequests('customer')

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

async function save() {
  const url = `${paths.api}/customers`
  if (await send(id ? `${url}/${encodeURIComponent(id)}` : url, id ? 'PUT' : 'POST', { ...form })) {
    await navigateTo(listPath)
  }
}
</script>

<template>
  <RecordForm
    :is-pending="isPending"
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
      hint="Not checked with LHDN"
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
    <FormField
      v-for="contactField in contactFields"
      :key="contactField.name"
      v-model="form[contactField.name]"
      v-bind="contactField"
      :errors="fieldErrors[contactField.name]"
    />
  </RecordForm>
</template>
