<script setup lang="ts">
import type { CreditNote } from '~/composables/useCreditNote'

// Show it with v-if, so that it opens at once.
const { note } = defineProps<{ note: CreditNote }>()
const emit = defineEmits<{ cancelled: [note: CreditNote], close: [] }>()

// The same as the server allows.
const LONGEST_REASON = 300

const url = `${useCompanyPaths().api}/credit-notes/${encodeURIComponent(note.id)}/cancel`
const { fieldErrors, requestError, isPending, request } = useRecordRequests('credit note')
const dialog = useTemplateRef('dialog')
const reason = ref('')

// A cancelled invoice gave all its goods back, so the stock stays as it is.
const takesStock = computed(() => note.invoice.status !== 'cancelled' && note.lines.some(({ goods_returned: returned }) => returned))

async function cancelNote() {
  // The button is not really disabled meanwhile, because the browser would take the focus away.
  if (isPending.value) {
    return
  }
  const response = await request<{ data: CreditNote }>(url, 'POST', { reason: reason.value }, { action: 'cancelled' })

  if (response?.body) {
    dialog.value?.close()
    emit('cancelled', response.body.data)
  }
  else if (fieldErrors.value.reason) {
    await nextTick()
    dialog.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
  }
}

function keepOpenWhileCancelling(event: Event) {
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
    aria-labelledby="cancel-note-title"
    aria-describedby="cancel-note-message"
    @cancel="keepOpenWhileCancelling"
    @close="onClose"
  >
    <h2 id="cancel-note-title">
      Cancel credit note {{ note.number }}?
    </h2>
    <p id="cancel-note-message">
      Invoice {{ note.invoice.number }} then counts as if this note was never issued.
      {{ takesStock ? 'Goods that it added to the stock are taken out again.' : '' }}
      The number is not used again. This cannot be undone.
    </p>
    <form @submit.prevent="cancelNote">
      <FormField
        v-model="reason"
        name="reason"
        label="Reason"
        type="textarea"
        required
        :maxlength="LONGEST_REASON"
        :hint="`${reason.length} of ${LONGEST_REASON} characters.`"
        :errors="fieldErrors.reason"
      />
      <p
        v-if="requestError"
        role="alert"
        class="error"
      >
        {{ requestError }}
      </p>
      <div class="actions">
        <button
          type="submit"
          :aria-disabled="isPending"
        >
          {{ isPending ? 'Cancelling…' : 'Yes, cancel it' }}
        </button>
        <button
          type="button"
          :disabled="isPending"
          @click="dialog?.close()"
        >
          Keep credit note
        </button>
      </div>
    </form>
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
}

.error {
  color: #b91c1c;
}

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

[aria-disabled='true'] {
  color: #6b7280;
  cursor: default;
}
</style>
