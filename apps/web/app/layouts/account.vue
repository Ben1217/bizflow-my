<template>
  <div class="account">
    <header>InvoiceDesk</header>
    <main>
      <slot />
    </main>
  </div>
</template>

<style scoped>
.account {
  box-sizing: border-box;
  max-width: 26rem;
  min-height: 100vh;
  margin: 0 auto;
  padding: 1.5rem 1rem;
}

header {
  font-weight: 600;
}

/* The pages in this layout have the same links. */
main :deep(a) {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  color: #1d4ed8;
}
</style>
