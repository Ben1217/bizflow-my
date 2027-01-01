const INTERVALS = 4
const ROUND_STEPS = [1, 2, 5, 10]

/** The round numbers of the axis, from the lowest to the highest. They always include zero, and every value fits between them. */
export function chartTicks(values: number[]): number[] {
  const lowest = Math.min(0, ...values)
  const highest = Math.max(0, ...values)
  if (lowest === highest) {
    return [0]
  }

  const smallestStep = (highest - lowest) / INTERVALS
  const power = 10 ** Math.floor(Math.log10(smallestStep))
  const step = power * (ROUND_STEPS.find(round => round * power >= smallestStep) ?? 10)
  const first = Math.floor(lowest / step)

  return Array.from({ length: Math.ceil(highest / step) - first + 1 }, (_, index) => (first + index) * step)
}
