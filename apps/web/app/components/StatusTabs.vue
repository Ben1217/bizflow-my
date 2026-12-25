<script setup lang="ts">
// The choice lives in the address, so these are links and not ARIA tabs.
const { options } = defineProps<{ options: { value: string, label: string }[] }>()

const route = useRoute()
const tabs = computed(() => [{ value: undefined, label: 'All' }, ...options].map(({ value, label }) => ({
  label,
  // Page 1, because the old page number means nothing in another tab.
  to: { query: { ...route.query, status: value, page: undefined } },
  isCurrent: (route.query.status || undefined) === value,
})))
</script>

<template>
  <nav
    class="tabs"
    aria-label="Status"
  >
    <!-- The links differ only in their query, which the router ignores when it marks the current one. -->
    <NuxtLink
      v-for="tab in tabs"
      :key="tab.label"
      :to="tab.to"
      :aria-current="tab.isCurrent ? 'page' : 'false'"
    >
      {{ tab.label }}
    </NuxtLink>
  </nav>
</template>

<style scoped>
.tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 0.25rem;
  border-bottom: 1px solid #d1d5db;
}

a {
  display: flex;
  align-items: center;
  min-height: 44px;
  padding: 0 1rem;
  border-bottom: 3px solid transparent;
  color: inherit;
  text-decoration: none;
}

a:hover {
  background: #f3f4f6;
}

a:focus-visible {
  outline: 2px solid #1d4ed8;
}

a[aria-current='page'] {
  border-bottom-color: #1d4ed8;
  color: #1e3a8a;
  font-weight: 600;
}
</style>
