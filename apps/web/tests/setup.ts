import { vi } from 'vitest'

// Vitest waits for one second and has no setting for it. A computer that is short of memory can stop all programs for
// longer than that, and then tests failed that had nothing wrong. It only waits this long when something never happens.
const LONGEST_WAIT_MS = 10_000

const waitFor = vi.waitFor
vi.waitFor = (callback, options) => waitFor(callback, {
  timeout: LONGEST_WAIT_MS,
  ...(typeof options === 'number' ? { timeout: options } : options),
})
