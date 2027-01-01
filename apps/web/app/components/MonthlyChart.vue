<script setup lang="ts">
/** Two bars for each month. The same numbers must stand in a table beside it, so a screen reader skips the chart. */
export interface MonthFigures {
  month: string
  sales: string
  received: string
}

const { months } = defineProps<{ months: MonthFigures[] }>()

const PERCENT = 100
const series = [{ key: 'sales', label: 'Sales' }, { key: 'received', label: 'Received' }] as const

// Only the height of the bars comes from these numbers. Every amount that is shown stays text.
const ticks = computed(() => chartTicks(months.flatMap(({ sales, received }) => [Number(sales), Number(received)])))
const lowest = computed(() => ticks.value[0] ?? 0)
const range = computed(() => (ticks.value.at(-1) ?? 0) - lowest.value || 1)

const heightOf = (amount: number) => (amount - lowest.value) / range.value * PERCENT

function barStyle(amount: string) {
  const value = Number(amount)
  return { bottom: `${heightOf(Math.min(0, value))}%`, height: `${Math.abs(value) / range.value * PERCENT}%` }
}

const axisFormat = new Intl.NumberFormat('en-MY', { notation: 'compact' })
</script>

<template>
  <div
    class="chart"
    aria-hidden="true"
  >
    <ul class="legend">
      <li
        v-for="{ key, label } in series"
        :key="key"
      >
        <span
          class="key"
          :class="key"
        />{{ label }} (RM)
      </li>
    </ul>
    <div class="plot">
      <div
        v-for="tick in ticks"
        :key="tick"
        class="tick"
        :class="{ zero: tick === 0 }"
        :style="{ bottom: `${heightOf(tick)}%` }"
      >
        <span class="tick-label">{{ axisFormat.format(tick) }}</span>
      </div>
      <div class="months">
        <div
          v-for="figures in months"
          :key="figures.month"
          class="month"
        >
          <div
            v-for="{ key } in series"
            :key="key"
            class="slot"
          >
            <div
              class="bar"
              :class="[key, { negative: Number(figures[key]) < 0 }]"
              :style="barStyle(figures[key])"
            />
          </div>
          <span class="month-label">{{ formatMonth(figures.month) }}</span>
          <div class="tooltip">
            <strong>{{ formatMonth(figures.month, 'numeric') }}</strong>
            <span
              v-for="{ key, label } in series"
              :key="key"
            >{{ label }}: <b>{{ formatMoney(figures[key]) }}</b></span>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.chart {
  --sales: #257de0;
  --received: #f47230;
  --received-stripe: #b84a10;
  padding: 1rem;
  background: #fff;
}

.legend {
  display: flex;
  flex-wrap: wrap;
  gap: 0.25rem 1.5rem;
  margin: 0 0 1.25rem;
  padding: 0;
  list-style: none;
}

.key {
  display: inline-block;
  width: 0.875rem;
  height: 0.875rem;
  margin-right: 0.5rem;
  border-radius: 2px;
  vertical-align: -0.125rem;
}

.sales {
  background: var(--sales);
}

/* Striped, so that the two are also told apart without colour. */
.received {
  background: repeating-linear-gradient(45deg, var(--received) 0 4px, var(--received-stripe) 4px 6px);
}

.plot {
  position: relative;
  height: 14rem;
  margin: 0 0 1.75rem 3rem;
}

.tick {
  position: absolute;
  right: 0;
  left: 0;
  border-top: 1px solid #e7e7e7;
}

.tick.zero {
  border-color: #6b7280;
}

.tick-label {
  position: absolute;
  right: 100%;
  padding-right: 0.5rem;
  color: #4b5563;
  font-size: 0.8125rem;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  transform: translateY(-50%);
}

.months {
  position: absolute;
  display: grid;
  grid-auto-columns: 1fr;
  grid-auto-flow: column;
  inset: 0;
}

.month {
  position: relative;
  display: flex;
  justify-content: center;
  gap: 2px;
}

.month:hover {
  background: rgb(31 41 55 / 6%);
}

.slot {
  position: relative;
  width: 35%;
  max-width: 24px;
}

.bar {
  position: absolute;
  right: 0;
  left: 0;
  border-radius: 4px 4px 0 0;
}

.bar.negative {
  border-radius: 0 0 4px 4px;
}

.month-label {
  position: absolute;
  top: 100%;
  padding-top: 0.375rem;
  color: #4b5563;
  font-size: 0.8125rem;
}

.tooltip {
  position: absolute;
  z-index: 1;
  bottom: 100%;
  left: 0;
  display: none;
  flex-direction: column;
  padding: 0.5rem 0.75rem;
  border-radius: 0.375rem;
  background: #1f2937;
  color: #fff;
  font-size: 0.875rem;
  pointer-events: none;
  white-space: nowrap;
}

/* Or it would stick out of the page on a phone. */
.month:nth-child(n + 4) .tooltip {
  right: 0;
  left: auto;
}

.month:hover .tooltip {
  display: flex;
}

/* High contrast mode removes backgrounds. */
@media (forced-colors: active) {
  .bar,
  .key {
    forced-color-adjust: none;
  }
}
</style>
