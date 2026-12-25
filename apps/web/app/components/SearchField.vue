<script setup lang="ts">
defineProps<{ label: string }>()

const DEBOUNCE_MS = 300
const MAX_LENGTH = 300

const route = useRoute()
const addressSearch = computed(() => String(route.query.search ?? ''))
const text = ref(addressSearch.value)
let timer: ReturnType<typeof setTimeout> | undefined

function search() {
  clearTimeout(timer)
  if (text.value !== addressSearch.value) {
    // Page 1, because the old page number means nothing in the new results.
    navigateTo({ query: { ...route.query, search: text.value || undefined, page: undefined } }, { replace: true })
  }
}

function searchSoon() {
  clearTimeout(timer)
  timer = setTimeout(search, DEBOUNCE_MS)
}

// The menu link clears the search in the address, so the field follows it.
watch(addressSearch, (value) => {
  text.value = value
})

onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
  <form
    role="search"
    class="search"
    @submit.prevent="search"
  >
    <label for="search">{{ label }}</label>
    <input
      id="search"
      v-model="text"
      type="search"
      :maxlength="MAX_LENGTH"
      @input="searchSoon"
    >
  </form>
</template>

<style scoped>
.search {
  display: grid;
  gap: 0.25rem;
  max-width: 24rem;
  margin: 0.5rem 0 1rem;
}

label {
  font-weight: 600;
}

input {
  box-sizing: border-box;
  width: 100%;
  min-height: 44px;
  padding: 0 0.75rem;
  border: 1px solid #6b7280;
  border-radius: 0.375rem;
  background: #fff;
  font: inherit;
}

input:focus-visible {
  outline: 2px solid #1d4ed8;
}
</style>
