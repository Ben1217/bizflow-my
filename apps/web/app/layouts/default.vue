<script setup lang="ts">
const { data, error } = useCurrentUser()
const isSessionExpired = useSessionExpired()

const menuItems = computed(() => {
  // Until a user can switch companies, the first membership is the current company.
  const company = data.value?.data.companies[0]
  return [
    ...(company
      ? [
          { label: 'Dashboard', to: `/companies/${company.id}` },
          { label: 'Company profile', to: `/companies/${company.id}/profile` },
          { label: 'Invoices', to: `/companies/${company.id}/invoices` },
          { label: 'New invoice', to: `/companies/${company.id}/invoices/new` },
          { label: 'Customers', to: `/companies/${company.id}/customers` },
          { label: 'Products', to: `/companies/${company.id}/products` },
          { label: 'Stock', to: `/companies/${company.id}/stock` },
          { label: 'Tax rates', to: `/companies/${company.id}/tax-rates` },
          { label: 'MyInvois', to: `/companies/${company.id}/myinvois` },
        ]
      : []),
    { label: 'System health', to: '/health' },
  ]
})

const userLabel = computed(() => {
  if (error.value) {
    return error.value.status === 401 ? 'Not signed in' : 'User unavailable'
  }
  return data.value?.data.user.name ?? 'Loading…'
})
</script>

<template>
  <div class="layout">
    <header class="top-bar">
      <span>InvoiceDesk</span>
      <div class="user">
        <span class="user-name">{{ userLabel }}</span>
        <NuxtLink
          v-if="data"
          to="/logout"
          class="log-out"
        >
          Log out
        </NuxtLink>
      </div>
    </header>
    <nav
      class="side-menu"
      aria-label="Main"
    >
      <NuxtLink
        v-for="item in menuItems"
        :key="item.to"
        :to="item.to"
        class="menu-link"
      >
        {{ item.label }}
      </NuxtLink>
    </nav>
    <main class="content">
      <slot />
    </main>
    <SessionExpiredDialog
      v-if="isSessionExpired && data"
      :email="data.data.user.email"
    />
  </div>
</template>

<style>
body {
  margin: 0;
  color: #1f2937;
  background: #f9fafb;
  font-family: system-ui, sans-serif;
}
</style>

<style scoped>
.layout {
  display: grid;
  grid-template-rows: auto auto 1fr;
  min-height: 100vh;
}

.top-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.25rem 1rem;
  padding: 0.25rem 1rem;
  border-bottom: 1px solid #d1d5db;
  background: #fff;
  font-weight: 600;
}

.user {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 1rem;
}

.log-out {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  min-height: 44px;
  color: #1d4ed8;
  font-weight: 400;
}

.log-out:focus-visible {
  outline: 2px solid #1d4ed8;
}

.user-name {
  min-width: 0;
  font-weight: 400;
  overflow-wrap: anywhere;
}

.side-menu {
  display: flex;
  flex-wrap: wrap;
  gap: 0.25rem;
  padding: 0.5rem;
  border-bottom: 1px solid #d1d5db;
  background: #fff;
}

.menu-link {
  display: flex;
  align-items: center;
  min-height: 44px;
  padding: 0 0.75rem;
  border-radius: 0.375rem;
  color: inherit;
  text-decoration: none;
}

.menu-link:hover {
  background: #f3f4f6;
}

.menu-link:focus-visible {
  outline: 2px solid #1d4ed8;
}

.menu-link[aria-current='page'] {
  background: #dbeafe;
  color: #1e3a8a;
  font-weight: 600;
}

.content {
  min-width: 0;
  padding: 1rem;
}

@media (min-width: 768px) {
  .layout {
    grid-template-rows: auto 1fr;
    grid-template-columns: 14rem 1fr;
  }

  .top-bar {
    grid-column: 1 / -1;
  }

  .side-menu {
    flex-direction: column;
    flex-wrap: nowrap;
    border-right: 1px solid #d1d5db;
    border-bottom: 0;
  }

  .content {
    padding: 1.5rem;
  }
}
</style>
