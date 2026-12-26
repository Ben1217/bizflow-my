<script setup lang="ts">
// Show it with v-if, so that it opens at once.
const emit = defineEmits<{ disconnected: [], close: [] }>()

const paths = useCompanyPaths()
const { requestError, isPending, send } = useRecordRequests('connection')
const dialog = useTemplateRef('dialog')

async function disconnect() {
  // The button is not really disabled meanwhile, because the browser would take the focus away.
  if (isPending.value) {
    return
  }
  if (await send(`${paths.api}/myinvois-connection`, 'DELETE', undefined, { action: 'removed' })) {
    dialog.value?.close()
    emit('disconnected')
  }
}

function keepOpenWhileDisconnecting(event: Event) {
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
    aria-labelledby="disconnect-title"
    aria-describedby="disconnect-message"
    @cancel="keepOpenWhileDisconnecting"
    @close="onClose"
  >
    <h2 id="disconnect-title">
      Disconnect from MyInvois?
    </h2>
    <p id="disconnect-message">
      The client ID and both client secrets are deleted here. To connect again, you need to enter them again.
    </p>
    <p
      v-if="requestError"
      role="alert"
      class="error"
    >
      {{ requestError }}
    </p>
    <div class="actions">
      <button
        type="button"
        :aria-disabled="isPending"
        @click="disconnect"
      >
        {{ isPending ? 'Disconnecting…' : 'Disconnect' }}
      </button>
      <button
        type="button"
        :disabled="isPending"
        @click="dialog?.close()"
      >
        Cancel
      </button>
    </div>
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
