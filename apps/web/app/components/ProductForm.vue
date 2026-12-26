<script setup lang="ts">
export interface ProductFields {
  sku: string
  name: string
  description: string | null
  unit_code: string
  // Amounts stay text from the server to the input and back, because a JavaScript number can lose decimals.
  unit_price: string
  default_tax_rate_id: string | null
  classification_code: string | null
  track_stock: boolean
  reorder_level: string | null
}

// With an ID the form changes that product, without one it creates a new one.
const { id, initial } = defineProps<{ id?: string, initial?: ProductFields }>()

const paths = useCompanyPaths()
const listPath = `${paths.page}/products`
const { fieldErrors, requestError, isPending, send } = useRecordRequests('product')
const { data: taxRates, error: taxRatesError, refresh: reloadTaxRates } = useAllTaxRates()

const taxRateOptions = computed(() => taxRates.value?.map(({ id: value, name: label }) => ({ value, label })))

// Only the fields of the form, because the server refuses others such as the record ID.
const form = reactive<ProductFields>({
  sku: initial?.sku ?? '',
  name: initial?.name ?? '',
  description: initial?.description ?? null,
  unit_code: initial?.unit_code ?? '',
  unit_price: initial?.unit_price ?? '',
  default_tax_rate_id: initial?.default_tax_rate_id ?? null,
  classification_code: initial?.classification_code ?? null,
  track_stock: initial?.track_stock ?? false,
  reorder_level: initial?.reorder_level ?? null,
})

// Not before, because the list is long and most visits do not need it.
const needsUnitCodes = ref(false)

async function save() {
  const url = `${paths.api}/products`
  // The reorder level is hidden when stock is not tracked, so its old value is not sent either.
  const body = { ...form, reorder_level: form.track_stock ? form.reorder_level : null }

  if (await send(id ? `${url}/${encodeURIComponent(id)}` : url, id ? 'PUT' : 'POST', body)) {
    await navigateTo(listPath)
  }
}
</script>

<template>
  <div v-if="taxRatesError">
    <p role="alert">
      The tax rates could not be loaded.
    </p>
    <button
      type="button"
      class="retry"
      @click="reloadTaxRates()"
    >
      Try again
    </button>
  </div>
  <p
    v-else-if="!taxRateOptions"
    aria-live="polite"
  >
    Loading…
  </p>
  <RecordForm
    v-else
    :is-pending="isPending"
    :request-error="requestError"
    :cancel-to="listPath"
    @submit="save"
  >
    <FormField
      v-model="form.sku"
      name="sku"
      label="SKU"
      required
      :maxlength="50"
      hint="Your own code for this product, used only once"
      :errors="fieldErrors.sku"
    />
    <FormField
      v-model="form.name"
      name="name"
      label="Name"
      required
      :maxlength="300"
      :errors="fieldErrors.name"
    />
    <FormField
      v-model="form.description"
      name="description"
      label="Description"
      :maxlength="300"
      :errors="fieldErrors.description"
    />
    <FormField
      v-model="form.unit_code"
      name="unit_code"
      label="Unit code"
      required
      list="unit-codes"
      hint="From LHDN's list. Type a code or a name, for example C62 (one), KGM (kilogram) or HUR (hour)"
      :errors="fieldErrors.unit_code"
      @focusin="needsUnitCodes = true"
    />
    <LazyUnitCodeList
      v-if="needsUnitCodes"
      id="unit-codes"
    />
    <FormField
      v-model="form.unit_price"
      name="unit_price"
      label="Unit price (RM)"
      inputmode="decimal"
      required
      hint="Up to four decimals, for example 19.9000"
      :errors="fieldErrors.unit_price"
    />
    <FormField
      v-model="form.default_tax_rate_id"
      name="default_tax_rate_id"
      label="Default tax rate"
      type="select"
      required
      :options="taxRateOptions"
      :hint="taxRateOptions.length === 0 ? 'Add a tax rate first, under Tax rates in the menu' : undefined"
      :errors="fieldErrors.default_tax_rate_id"
    />
    <FormField
      v-model="form.classification_code"
      name="classification_code"
      label="Classification"
      type="select"
      required
      :options="classificationCodes"
      hint="From LHDN's list of classification codes"
      :errors="fieldErrors.classification_code"
    />
    <FormField
      v-model="form.track_stock"
      name="track_stock"
      label="Track stock"
      type="checkbox"
      :errors="fieldErrors.track_stock"
    />
    <FormField
      v-if="form.track_stock"
      v-model="form.reorder_level"
      name="reorder_level"
      label="Reorder level"
      inputmode="decimal"
      hint="Up to four decimals, in the unit above"
      :errors="fieldErrors.reorder_level"
    />
  </RecordForm>
</template>

<style scoped>
.retry {
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}
</style>
