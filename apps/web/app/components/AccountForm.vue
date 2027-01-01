<script setup lang="ts">
// The form of the pages for login and passwords: one button, the messages and the focus on a wrong field.
const { isPending, requestError } = defineProps<{
  submitLabel: string
  pendingLabel: string
  isPending: boolean
  requestError: string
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
    <button
      type="submit"
      :disabled="isPending"
    >
      {{ isPending ? pendingLabel : submitLabel }}
    </button>
  </form>
</template>

<style scoped>
.request-error {
  color: #b91c1c;
}

button {
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}
</style>
