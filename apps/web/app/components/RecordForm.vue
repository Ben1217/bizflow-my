<script setup lang="ts">
// The frame around every create and edit form: the save button, the messages and the focus on a wrong field.
const { isPending, requestError } = defineProps<{
  isPending: boolean
  requestError: string
  cancelTo: string
}>()

const emit = defineEmits<{ submit: [] }>()

const formElement = useTemplateRef('formElement')

watch(() => isPending, async (pending) => {
  if (!pending && requestError) {
    await nextTick()
    formElement.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
  }
})
</script>

<template>
  <form
    ref="formElement"
    class="form"
    @submit.prevent="emit('submit')"
  >
    <slot />
    <p
      v-if="requestError"
      role="alert"
      class="request-error"
    >
      {{ requestError }}
    </p>
    <div class="actions">
      <button
        type="submit"
        :disabled="isPending"
      >
        {{ isPending ? 'Saving…' : 'Save' }}
      </button>
      <NuxtLink
        :to="cancelTo"
        class="cancel"
      >
        Cancel
      </NuxtLink>
    </div>
  </form>
</template>

<style scoped>
.form {
  max-width: 36rem;
}

.request-error {
  color: #b91c1c;
}

.actions {
  display: flex;
  gap: 1rem;
}

button {
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}

.cancel {
  display: flex;
  align-items: center;
  min-height: 44px;
  color: #1d4ed8;
}
</style>
