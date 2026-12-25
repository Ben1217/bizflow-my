<script setup lang="ts">
export interface TaxRateFields {
  name: string
  tax_type_code: string | null
  percentage: string | number | null
  is_exempt: boolean
  exemption_reason: string | null
}

// With an ID the form changes that tax rate, without one it creates a new one.
const { id, initial } = defineProps<{ id?: string, initial?: TaxRateFields }>()

const paths = useCompanyPaths()
const listPath = `${paths.page}/tax-rates`
const { fieldErrors, requestError, isPending, refuse, send } = useRecordRequests('tax rate')

const form = reactive<TaxRateFields>({
  name: initial?.name ?? '',
  tax_type_code: initial?.tax_type_code ?? null,
  percentage: initial?.percentage ?? null,
  is_exempt: initial?.is_exempt ?? false,
  exemption_reason: initial?.exemption_reason ?? null,
})

async function save() {
  const errors = exemptionErrors(form)
  if (Object.keys(errors).length > 0) {
    await refuse(errors)
    return
  }

  const url = `${paths.api}/tax-rates`
  // The reason field is hidden for a rate that is not exempt, so its old text is not sent either.
  const body = { ...form, exemption_reason: form.is_exempt ? form.exemption_reason : null }

  if (await send(id ? `${url}/${encodeURIComponent(id)}` : url, id ? 'PUT' : 'POST', body)) {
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
      :maxlength="100"
      :errors="fieldErrors.name"
    />
    <FormField
      v-model="form.tax_type_code"
      name="tax_type_code"
      label="Tax type"
      type="select"
      required
      :options="taxTypes"
      hint="From LHDN's list of tax types"
      :errors="fieldErrors.tax_type_code"
    />
    <FormField
      v-model="form.percentage"
      name="percentage"
      label="Percentage"
      type="number"
      required
      :min="0"
      :max="100"
      :step="0.01"
      :errors="fieldErrors.percentage"
    />
    <FormField
      v-model="form.is_exempt"
      name="is_exempt"
      label="Exempt from tax"
      type="checkbox"
      :errors="fieldErrors.is_exempt"
    />
    <FormField
      v-if="form.is_exempt"
      v-model="form.exemption_reason"
      name="exemption_reason"
      label="Reason for exemption"
      :maxlength="300"
      hint="Required for an exempt rate, for example the exemption certificate number"
      :errors="fieldErrors.exemption_reason"
    />
  </RecordForm>
</template>
