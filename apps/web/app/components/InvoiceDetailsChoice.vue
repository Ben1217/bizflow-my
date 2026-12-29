<script setup lang="ts">
import type { DetailsChoice } from '~/composables/useInvoiceCorrection'

const { name, newer } = defineProps<{
  name: string
  legend: string
  // The details that are different today. Undefined while they are not known, and null when they could not be loaded.
  newer: string[] | null | undefined
  // Where the user can change them.
  link: string
  linkLabel: string
}>()
const choice = defineModel<DetailsChoice>({ required: true })

const options: { value: DetailsChoice, label: string }[] = [
  { value: 'saved', label: 'Keep the details on the invoice' },
  { value: 'current', label: 'Use the details of today' },
]

const comparison = computed(() => {
  if (newer === undefined) {
    return 'Comparing with the details of today…'
  }
  if (newer === null) {
    return 'The details of today could not be compared. The review shows what changes.'
  }
  return newer.length ? `Different now: ${newer.map(partyFieldLabel).join(', ')}` : 'No differences'
})
</script>

<template>
  <fieldset :aria-describedby="`${name}-newer`">
    <legend>{{ legend }}</legend>
    <label
      v-for="{ value, label } in options"
      :key="value"
    >
      <input
        v-model="choice"
        type="radio"
        :name="name"
        :value="value"
      >
      {{ label }}
    </label>
    <p :id="`${name}-newer`">
      {{ comparison }}
    </p>
    <!-- In a new tab, because this form would lose what was typed. -->
    <a
      :href="link"
      target="_blank"
    >{{ linkLabel }} (opens in a new tab)</a>
  </fieldset>
</template>

<style scoped>
fieldset {
  min-width: 0;
  margin: 0 0 1rem;
  padding: 0.5rem 1rem;
  border: 1px solid #d1d5db;
  border-radius: 0.5rem;
  background: #fff;
}

legend {
  font-weight: 600;
}

label {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  min-height: 44px;
}

input {
  flex: none;
  width: 1.25rem;
  height: 1.25rem;
  margin: 0;
}

p {
  margin: 0.25rem 0;
  color: #4b5563;
}

a {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  color: #1d4ed8;
}
</style>
