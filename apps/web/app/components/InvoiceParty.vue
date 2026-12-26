<script setup lang="ts">
import type { InvoicePartyDetails } from '~/composables/useInvoiceForm'

const { heading, party } = defineProps<{ heading: string, party: InvoicePartyDetails }>()

const address = computed(() => [
  party.address_line_1,
  party.address_line_2,
  party.address_line_3,
  [party.postcode, party.city].filter(Boolean).join(' '),
  [party.state, party.country_code].filter(Boolean).join(', '),
].filter(Boolean))

const details = computed(() => [
  { label: 'TIN', value: party.tin },
  { label: 'Registration number', value: party.registration_number },
  { label: 'SST number', value: party.sst_number },
  { label: 'Phone', value: party.phone },
  { label: 'Email', value: party.email },
].filter(({ value }) => value))
</script>

<template>
  <section>
    <h2>{{ heading }}</h2>
    <p class="name">
      {{ party.name }}
    </p>
    <address v-if="address.length">
      <div
        v-for="(line, index) in address"
        :key="index"
      >
        {{ line }}
      </div>
    </address>
    <dl>
      <div
        v-for="{ label, value } in details"
        :key="label"
      >
        <dt>{{ label }}</dt>
        <dd>{{ value }}</dd>
      </div>
    </dl>
  </section>
</template>

<style scoped>
section {
  overflow-wrap: anywhere;
}

.name {
  margin: 0;
  font-weight: 600;
}

address {
  font-style: normal;
}

dl > div {
  display: flex;
  flex-wrap: wrap;
  gap: 0 0.5rem;
  padding: 0.125rem 0;
}

dt::after {
  content: ':';
}

dd {
  margin: 0;
}
</style>
