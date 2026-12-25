<script setup lang="ts">
import type { Invoice } from '~/composables/useInvoiceForm'

// Show it with v-if, so that it opens at once.
const { url, message } = defineProps<{
  // Where the newer version is.
  url: string
  // Why the server refused the save.
  message: string
}>()
const emit = defineEmits<{ loaded: [invoice: Invoice], close: [] }>()

const dialog = useTemplateRef('dialog')
const isLoading = ref(false)
const loadError = ref('')

async function load() {
  // The button is not really disabled while loading, because the browser would take the focus away.
  if (isLoading.value) {
    return
  }
  isLoading.value = true
  loadError.value = ''
  try {
    const { data } = await $fetch<{ data: Invoice }>(url)
    dialog.value?.close()
    emit('loaded', data)
  }
  catch {
    loadError.value = 'The newer version could not be loaded. Check your connection and try again.'
  }
  finally {
    isLoading.value = false
  }
}

function keepOpenWhileLoading(event: Event) {
  if (isLoading.value) {
    event.preventDefault()
  }
}

onMounted(() => dialog.value?.showModal())
</script>

<template>
  <dialog
    ref="dialog"
    aria-labelledby="conflict-title"
    aria-describedby="conflict-message"
    @cancel="keepOpenWhileLoading"
    @close="emit('close')"
  >
    <h2 id="conflict-title">
      This draft changed somewhere else
    </h2>
    <div id="conflict-message">
      <p>{{ message }}</p>
      <p>
        The newer version replaces what you see here. Your changes since the last save are not in it,
        so copy any text that you still need first.
      </p>
    </div>
    <p
      v-if="loadError"
      role="alert"
      class="error"
    >
      {{ loadError }}
    </p>
    <div class="actions">
      <button
        type="button"
        :aria-disabled="isLoading"
        @click="load"
      >
        {{ isLoading ? 'Loading…' : 'Load the newer version' }}
      </button>
      <button
        type="button"
        :disabled="isLoading"
        @click="dialog?.close()"
      >
        Keep my text open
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
</style>
