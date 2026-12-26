<script setup lang="ts">
export interface StockedProduct {
  id: string
  name: string
  unit_code: string
  // Text, because a JavaScript number can lose decimals.
  stock_level: string
  has_stock_history: boolean
}

// Show it with v-if, so that it opens at once and starts empty every time.
const { product } = defineProps<{ product: StockedProduct }>()
const emit = defineEmits<{ saved: [], close: [] }>()

const paths = useCompanyPaths()
const { fieldErrors, requestError, isPending, send } = useRecordRequests('stock change')
const dialog = useTemplateRef('dialog')

const form = reactive({ reason: null as string | null, quantity: '', note: null as string | null })

const reasons = computed(() => product.has_stock_history
  ? stockReasons.filter(({ value }) => value !== OPENING_BALANCE)
  : stockReasons)
const quantityLabel = computed(() =>
  stockReasons.find(({ value }) => value === form.reason)?.quantityLabel ?? 'Quantity')

async function save() {
  const url = `${paths.api}/products/${encodeURIComponent(product.id)}/stock-movements`

  if (await send(url, 'POST', { ...form })) {
    emit('saved')
    closeDialog()
  }
}

// Closing it first lets the browser return the focus to the button that opened it.
function closeDialog() {
  dialog.value?.close()
}

function keepOpenWhileSaving(event: Event) {
  if (isPending.value) {
    event.preventDefault()
  }
}

// Pressing Esc twice closes it even so. It then opens again, or the answer of the server would never be shown.
function onClose() {
  if (isPending.value) {
    dialog.value?.showModal()
    return
  }
  emit('close')
}

onMounted(() => dialog.value?.showModal())
</script>

<template>
  <dialog
    ref="dialog"
    aria-labelledby="stock-dialog-title"
    @cancel="keepOpenWhileSaving"
    @close="onClose"
  >
    <h2 id="stock-dialog-title">
      Adjust stock of {{ product.name }}
    </h2>
    <!-- Named as a unit code, because the code for a ream is RM, which would look like ringgit. -->
    <p>Current level: {{ formatQuantity(product.stock_level) }} (unit code {{ product.unit_code }})</p>
    <RecordForm
      :is-pending="isPending"
      :request-error="requestError"
      @submit="save"
      @cancel="closeDialog"
    >
      <FormField
        v-model="form.reason"
        name="reason"
        label="Reason"
        type="select"
        required
        :options="reasons"
        :errors="fieldErrors.reason"
      />
      <FormField
        v-model="form.quantity"
        name="quantity"
        :label="quantityLabel"
        inputmode="decimal"
        required
        hint="Up to four decimals"
        :errors="fieldErrors.quantity"
      />
      <FormField
        v-model="form.note"
        name="note"
        label="Note"
        :maxlength="300"
        :errors="fieldErrors.note"
      />
    </RecordForm>
  </dialog>
</template>

<style scoped>
dialog {
  box-sizing: border-box;
  width: min(32rem, calc(100vw - 2rem));
  padding: 1.5rem;
  border: 1px solid #6b7280;
  border-radius: 0.5rem;
  color: inherit;
}

dialog::backdrop {
  background: rgb(0 0 0 / 50%);
}

h2 {
  margin-top: 0;
  overflow-wrap: anywhere;
}
</style>
