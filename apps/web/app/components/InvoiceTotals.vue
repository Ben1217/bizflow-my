<script setup lang="ts">
const { totals, showsRounding, finalLabel = 'Total payable' } = defineProps<{
  // Empty while a line cannot be calculated yet.
  totals: Omit<InvoiceAmounts, 'lines'> | null
  showsRounding: boolean
  // Nobody pays the total of a credit or debit note.
  finalLabel?: string
}>()

const rows = computed(() => [
  { label: 'Total excluding tax', amount: totals?.total_excluding_tax },
  { label: 'Tax', amount: totals?.total_tax },
  { label: 'Total including tax', amount: totals?.total_including_tax },
  ...(showsRounding ? [{ label: 'Rounding', amount: totals?.rounding }] : []),
  { label: finalLabel, amount: totals?.total_payable },
])
</script>

<template>
  <dl>
    <div
      v-for="{ label, amount } in rows"
      :key="label"
    >
      <dt>{{ label }}</dt>
      <dd>{{ amount === undefined ? '–' : `RM ${formatMoney(amount)}` }}</dd>
    </div>
  </dl>
</template>

<style scoped>
dl {
  max-width: 24rem;
  margin: 1rem 0;
}

dl > div {
  display: flex;
  justify-content: space-between;
  gap: 1rem;
  padding: 0.25rem 0;
}

dl > div:last-child {
  border-top: 1px solid #6b7280;
  font-weight: 600;
}

dd {
  margin: 0;
  text-align: right;
  overflow-wrap: anywhere;
}
</style>
