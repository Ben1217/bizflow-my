<script setup lang="ts">
import type { CreditNote } from '~/composables/useNote'

const { note } = defineProps<{ note: CreditNote }>()
const emit = defineEmits<{ updated: [note: CreditNote], sent: [] }>()

// A cancelled invoice gave all its goods back, so the stock stays as it is.
const takesStock = computed(() => note.invoice.status !== 'cancelled' && note.lines.some(({ goods_returned: returned }) => returned))

function goodsOf(line: CreditNote['lines'][number]) {
  // A service has no goods, and an amount never returns any.
  return line.goods_returned === null || line.product_id === null ? '–' : line.goods_returned ? 'Yes' : 'No'
}
</script>

<template>
  <NoteDetails
    noun="credit note"
    lines-heading="Credited lines"
    final-label="Total credited"
    :note="note"
    :takes-stock="takesStock"
    @updated="changed => emit('updated', changed)"
    @sent="emit('sent')"
  >
    <template #headings>
      <th
        scope="col"
        class="number"
      >
        Credited
      </th>
      <th scope="col">
        Goods came back
      </th>
    </template>
    <template #cells="{ line }">
      <td class="amount number">
        {{ line.credits === 'amount' ? 'Amount only' : `${formatQuantity(line.quantity)} ${line.unit_code}` }}
      </td>
      <td>{{ goodsOf(line) }}</td>
    </template>
  </NoteDetails>
</template>

<style scoped src="~/assets/list-page.css"></style>

<style scoped>
.number {
  text-align: right;
}
</style>
