<script setup lang="ts">
import type { InvoiceSubmission } from '~/composables/useInvoiceForm'

defineProps<{ errors: InvoiceSubmission['errors'] }>()
</script>

<template>
  <ul>
    <li
      v-for="(error, index) in errors"
      :key="index"
    >
      {{ error.message }}<template v-if="error.code">
        ({{ error.code }})
      </template>
    </li>
  </ul>
</template>

<style scoped>
li {
  overflow-wrap: anywhere;
}
</style>
