<script setup lang="ts">
import type { CreditLine } from '~/composables/useCreditNoteForm'
import type { CreditLeft } from '~/composables/useInvoiceForm'

const { limit } = defineProps<{
  limit: CreditLeft | undefined
  asksAboutGoods: boolean
  errors: Record<'quantity' | 'amount' | 'goods_returned', string[] | undefined>
}>()

const line = defineModel<CreditLine>({ required: true })

const hasQuantity = computed(() => Number(limit?.quantity ?? 0) > 0)
const hasAmount = computed(() => Number(limit?.taxable ?? 0) > 0)

const kinds = computed(() => [
  ...(hasQuantity.value ? [{ value: 'quantity', label: 'A quantity' }] : []),
  ...(hasAmount.value ? [{ value: 'amount', label: 'An amount' }] : []),
])

const answers = [
  { value: 'yes', label: 'Yes, add them to the stock' },
  { value: 'no', label: 'No, leave the stock as it is' },
]

const idOf = (name: string) => `line-${line.value.position}-${name}`
</script>

<template>
  <fieldset>
    <legend>{{ line.position }}. {{ line.details.description }}</legend>
    <p v-if="!limit || kinds.length === 0">
      This line is fully credited.
    </p>
    <template v-else>
      <p>
        Left to credit: {{ formatQuantity(limit.quantity) }} {{ line.details.unit_code }}, RM {{ formatMoney(limit.taxable) }} before tax
      </p>
      <div class="fields">
        <FormField
          v-model="line.credits"
          :name="idOf('credits')"
          label="Credit"
          type="select"
          :options="kinds"
        />
        <FormField
          v-if="line.credits === 'quantity'"
          v-model="line.quantity"
          :name="idOf('quantity')"
          label="Quantity to credit"
          inputmode="decimal"
          required
          :errors="errors.quantity"
        />
        <FormField
          v-if="line.credits === 'quantity' && asksAboutGoods"
          v-model="line.goodsReturned"
          :name="idOf('goods')"
          label="Did the goods come back?"
          type="select"
          required
          :options="answers"
          :errors="errors.goods_returned"
        />
        <FormField
          v-if="line.credits === 'amount'"
          v-model="line.amount"
          :name="idOf('amount')"
          label="Amount before tax (RM)"
          inputmode="decimal"
          required
          hint="The tax is added with the rate of this line. The stock does not change."
          :errors="errors.amount"
        />
      </div>
    </template>
  </fieldset>
</template>

<style scoped>
fieldset {
  min-width: 0;
  margin: 0 0 1rem;
  padding: 0 1rem;
  border: 1px solid #d1d5db;
  border-radius: 0.5rem;
  background: #fff;
}

legend {
  font-weight: 600;
  overflow-wrap: anywhere;
}

.fields {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 0 1rem;
}

@media (min-width: 768px) {
  .fields {
    grid-template-columns: repeat(3, minmax(0, 1fr));
    align-items: start;
  }
}
</style>
