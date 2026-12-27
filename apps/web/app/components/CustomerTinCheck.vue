<script setup lang="ts">
import type { SavedCustomer } from '~/components/CustomerForm.vue'

const { customer, isChanged, isPending } = defineProps<{
  // As it is saved, because that is what LHDN is asked about.
  customer: SavedCustomer
  // Whether the form has another TIN or ID than the saved one.
  isChanged: boolean
  isPending: boolean
  // Why the last check gave no result.
  problem: string
  // What happened, for screen readers too.
  message: string
}>()
const emit = defineEmits<{ check: [] }>()

const status = computed(() => {
  const label = tinStatusLabel(customer.tin_status)
  return customer.tin_checked_at ? `${label}, checked on ${formatDateTime(customer.tin_checked_at)}` : label
})
</script>

<template>
  <section aria-labelledby="tin-check-heading">
    <h2 id="tin-check-heading">
      TIN check
    </h2>
    <p>TIN and ID at LHDN: <strong>{{ status }}</strong></p>
    <p
      v-if="customer.tin_advice"
      class="problem"
    >
      {{ customer.tin_advice }}
    </p>
    <p role="status">
      {{ message }}
    </p>
    <p
      v-if="problem"
      role="alert"
      class="problem"
    >
      {{ problem }}
    </p>
    <p v-if="customer.tin_check_obstacle">
      {{ customer.tin_check_obstacle }}
    </p>
    <template v-else>
      <p v-if="isChanged">
        Save the customer to check the new details.
      </p>
      <button
        type="button"
        :disabled="isPending || isChanged"
        @click="emit('check')"
      >
        {{ isPending ? 'Checking…' : 'Check TIN with LHDN' }}
      </button>
    </template>
  </section>
</template>

<style scoped>
section {
  margin: 0 0 1.5rem;
  padding: 1rem;
  border: 1px solid #6b7280;
  border-radius: 0.375rem;
}

h2 {
  margin: 0;
  font-size: 1rem;
}

p {
  margin: 0.5rem 0;
  overflow-wrap: anywhere;
}

p:empty {
  margin: 0;
}

.problem {
  color: #b91c1c;
}

button {
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}
</style>
