import { defineVitestConfig } from '@nuxt/test-utils/config'

export default defineVitestConfig({
  test: {
    environment: 'nuxt',
    include: ['tests/**/*.test.ts'],
    setupFiles: ['tests/setup.ts'],
    // A test takes less than a second. A computer that is short of memory can stop all programs for longer than that.
    testTimeout: 30_000,
  },
})
