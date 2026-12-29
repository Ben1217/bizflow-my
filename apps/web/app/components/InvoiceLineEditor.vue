<script setup lang="ts">
import type { TaxRateOption } from '~/composables/useAllTaxRates'
import type { EditedLine } from '~/composables/useInvoiceForm'

/** What the product list sends for each product. */
interface PickedProduct {
  id: string
  sku: string
  name: string
  unit_code: string
  unit_price: string
  default_tax_rate_id: string
  classification_code: string
}

const { number, taxRates } = defineProps<{
  // The position that the user sees, from 1.
  number: number
  taxRates: TaxRateOption[]
  errors: FieldErrors
  total?: string
}>()

const line = defineModel<EditedLine>({ required: true })
const emit = defineEmits<{ picked: [], remove: [] }>()

const productsUrl = `${useCompanyPaths().api}/products`
const taxRateOptions = computed(() => [
  ...(line.value.saved?.tax_name ? [{ value: SAVED_TAX, label: `${line.value.saved.tax_name} (saved on this invoice)` }] : []),
  ...taxRates.map(({ id: value, name: label }) => ({ value, label })),
])
const idOf = (field: string) => lineFieldId(line.value.key, field)

function fillFrom(product: PickedProduct) {
  Object.assign(line.value.fields, {
    description: product.name,
    classification_code: product.classification_code,
    unit_code: product.unit_code,
    unit_price: formatPrice(product.unit_price),
    // A corrected line keeps its saved tax until the user picks a rate.
    tax_rate_id: line.value.fields.tax_rate_id === SAVED_TAX ? SAVED_TAX : product.default_tax_rate_id,
  })
  emit('picked')
}
</script>

<template>
  <!-- data-field tells InvoiceFields which field a key was pressed in. -->
  <div
    role="group"
    class="line"
    :aria-label="`Line ${number}`"
  >
    <RecordPicker
      v-model="line.fields.product_id"
      v-model:text="line.product_sku"
      data-field="product_id"
      class="product"
      :name="idOf('product_id')"
      label="Product"
      :url="productsUrl"
      :option-label="(product: PickedProduct) => `${product.sku} – ${product.name}`"
      :chosen-label="(product: PickedProduct) => product.sku"
      empty-message="No product matches. Write it in Description instead."
      :errors="errors.product_id"
      @pick="fillFrom"
    />
    <FormField
      v-model="line.fields.description"
      data-field="description"
      class="description"
      :name="idOf('description')"
      label="Description"
      :maxlength="300"
      :errors="errors.description"
    />
    <FormField
      v-model="line.fields.classification_code"
      data-field="classification_code"
      class="classification"
      :name="idOf('classification_code')"
      label="Classification"
      type="select"
      :options="classificationCodes"
      :errors="errors.classification_code"
    />
    <FormField
      v-model="line.fields.unit_code"
      data-field="unit_code"
      class="unit"
      :name="idOf('unit_code')"
      label="Unit code"
      list="unit-codes"
      :errors="errors.unit_code"
    />
    <FormField
      v-model="line.fields.quantity"
      data-field="quantity"
      class="quantity"
      :name="idOf('quantity')"
      label="Quantity"
      inputmode="decimal"
      required
      :errors="errors.quantity"
    />
    <FormField
      v-model="line.fields.unit_price"
      data-field="unit_price"
      class="price"
      :name="idOf('unit_price')"
      label="Unit price"
      inputmode="decimal"
      required
      :errors="errors.unit_price"
    />
    <FormField
      v-model="line.fields.discount"
      data-field="discount"
      class="discount"
      :name="idOf('discount')"
      label="Discount"
      inputmode="decimal"
      required
      :errors="errors.discount"
    />
    <FormField
      v-model="line.fields.tax_rate_id"
      data-field="tax_rate_id"
      class="tax"
      :name="idOf('tax_rate_id')"
      label="Tax rate"
      type="select"
      :options="taxRateOptions"
      :errors="errors.tax_rate_id"
    />
    <div class="total">
      <span class="total-label">Total (RM)</span>
      <span class="line-total">{{ total === undefined ? '–' : formatMoney(total) }}</span>
    </div>
    <button
      type="button"
      class="remove"
      :aria-label="`Remove line ${number}`"
      @click="emit('remove')"
    >
      Remove
    </button>
  </div>
</template>

<style scoped>
.line {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.75rem;
  padding: 1rem;
  border: 1px solid #d1d5db;
  border-radius: 0.5rem;
  background: #fff;
}

/* The grid sets the distances here. */
.line > * {
  align-content: start;
  margin-bottom: 0;
}

.product,
.description,
.classification,
.tax {
  grid-column: 1 / -1;
}

.total {
  display: grid;
  gap: 0.25rem;
}

.total-label {
  font-weight: 600;
}

.line-total {
  display: flex;
  align-items: center;
  min-height: 44px;
  overflow-wrap: anywhere;
}

.remove {
  align-self: end;
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}

@media (min-width: 1024px) {
  .line {
    grid-template-columns: repeat(12, minmax(0, 1fr));
  }

  .product {
    grid-column: span 3;
  }

  .description {
    grid-column: span 5;
  }

  .classification,
  .tax {
    grid-column: span 3;
  }

  .unit {
    grid-column: span 1;
  }

  .quantity,
  .price,
  .discount,
  .total {
    grid-column: span 2;
  }

  .remove {
    grid-column: span 1;
    align-self: start;
    margin-top: 1.6rem;
    padding: 0;
  }
}
</style>
