<script setup lang="ts">
// Temporary page: proves the browser reaches Laravel, MySQL and Redis through the proxy.
interface Health {
  status: 'ok' | 'error'
  services: { mysql: boolean, redis: boolean }
}

const { data, error, status, refresh } = useFetch<Health>('/api/health', {
  // A failing service answers 503 with a body that says which one, so keep the body.
  ignoreResponseError: true,
})

const isPending = computed(() => status.value === 'idle' || status.value === 'pending')

// The proxy answers with an empty body when Laravel itself is down.
const services = computed(() => {
  const result = error.value ? undefined : data.value?.services
  return result && [
    { name: 'MySQL', isUp: result.mysql },
    { name: 'Redis', isUp: result.redis },
  ]
})

useSeoMeta({ title: 'System health - InvoiceDesk' })
</script>

<template>
  <section>
    <h1>System health</h1>
    <div aria-live="polite">
      <p v-if="isPending">
        Checking…
      </p>
      <ul
        v-else-if="services"
        class="services"
      >
        <li
          v-for="service in services"
          :key="service.name"
          :class="service.isUp ? 'up' : 'down'"
        >
          {{ service.name }}: {{ service.isUp ? 'OK' : 'Not answering' }}
        </li>
      </ul>
      <p
        v-else
        class="down"
      >
        The API could not be reached.
      </p>
    </div>
    <button
      type="button"
      :disabled="isPending"
      @click="refresh()"
    >
      Check again
    </button>
  </section>
</template>

<style scoped>
.services {
  padding: 0;
  list-style: none;
}

.up,
.down {
  max-width: 20rem;
  margin: 0 0 0.5rem;
  padding: 0.75rem;
  border-radius: 0.375rem;
}

.up {
  background: #dcfce7;
  color: #14532d;
}

.down {
  background: #fee2e2;
  color: #7f1d1d;
}

button {
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}
</style>
