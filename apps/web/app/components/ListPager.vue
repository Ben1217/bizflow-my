<script setup lang="ts">
defineProps<{ currentPage: number, lastPage: number }>()

const route = useRoute()
const toPage = (page: number) => ({ query: { ...route.query, page } })
</script>

<template>
  <nav
    v-if="lastPage > 1"
    class="pager"
    aria-label="Pages"
  >
    <NuxtLink
      v-if="currentPage > 1"
      :to="toPage(currentPage - 1)"
    >
      Previous
    </NuxtLink>
    <span>Page {{ currentPage }} of {{ lastPage }}</span>
    <NuxtLink
      v-if="currentPage < lastPage"
      :to="toPage(currentPage + 1)"
    >
      Next
    </NuxtLink>
  </nav>
</template>

<style scoped>
.pager {
  display: flex;
  align-items: center;
  gap: 1rem;
  margin-top: 1rem;
}

a {
  display: flex;
  align-items: center;
  min-height: 44px;
  color: #1d4ed8;
}
</style>
