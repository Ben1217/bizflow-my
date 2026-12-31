<script setup lang="ts" generic="AnyNote extends Note">
import type { Note, NoteNoun } from '~/composables/useNote'

// Show it with v-if, so that it opens at once.
const { noun, note } = defineProps<{
  noun: NoteNoun
  note: AnyNote
  // Whether goods that the note added to the stock are taken out again.
  takesStock?: boolean
}>()
const emit = defineEmits<{ cancelled: [note: AnyNote], reloaded: [note: AnyNote], close: [] }>()

// As long as LHDN allows.
const LONGEST_REASON = 300

const url = `${useCompanyPaths().api}/${documentFolder(noun)}/${encodeURIComponent(note.id)}`
const { fieldErrors, requestError, isPending, request } = useRecordRequests(noun)
const dialog = useTemplateRef('dialog')
const reason = ref('')

const hint = computed(() => {
  const count = `${reason.value.length} of ${LONGEST_REASON} characters.`
  return note.status === 'valid' ? `${count} It is sent to LHDN.` : count
})

async function cancelNote() {
  // The button is not really disabled meanwhile, because the browser would take the focus away.
  if (isPending.value) {
    return
  }
  const response = await request<{ data: AnyNote }>(`${url}/cancel`, 'POST', { reason: reason.value }, { action: 'cancelled' })

  if (response?.body) {
    dialog.value?.close()
    emit('cancelled', response.body.data)
    return
  }
  if (fieldErrors.value.reason) {
    await nextTick()
    dialog.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
    return
  }
  await reload()
}

/** The note may have changed even so, for example when LHDN gave no clear answer. */
async function reload() {
  try {
    const { data } = await $fetch<{ data: AnyNote }>(url)
    emit('reloaded', data)
  }
  catch {
    // The dialog already says what went wrong, and the page behind it stays as it was.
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
      Cancel {{ noun }} {{ note.number }}?
    </h2>
    <p id="cancel-note-message">
      {{ note.status === 'valid' ? 'It is cancelled at LHDN and in this app.' : '' }}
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
        :hint="hint"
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
          Keep {{ noun }}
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
