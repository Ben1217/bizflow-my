<script setup lang="ts">
import unitCodes from '~/data/unitCodes.json'

// Show it as LazyUnitCodeList, because the list is long. The fields that use it name its ID in their "list".
defineProps<{ id: string }>()
</script>

<template>
  <datalist :id="id">
    <option
      v-for="(name, code) in unitCodes"
      :key="code"
      :value="code"
    >
      {{ name }}
    </option>
  </datalist>
</template>
