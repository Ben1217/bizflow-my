import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises } from '@vue/test-utils'
import { setResponseStatus, type H3Event } from 'h3'
import { beforeEach, expect, test, vi } from 'vitest'
import HealthPage from '~/pages/health.vue'

const respond = vi.fn<(event: H3Event) => unknown>()
registerEndpoint('/api/health', event => respond(event))

async function mountPage() {
  const page = await mountSuspended(HealthPage)
  await vi.waitFor(() => expect(page.text()).not.toContain('Checking'))
  await flushPromises()
  return page
}

beforeEach(() => {
  clearNuxtData()
  respond.mockReset()
})

test('shows both services as OK when the API is healthy', async () => {
  respond.mockReturnValue({ status: 'ok', services: { mysql: true, redis: true } })

  const page = await mountPage()

  expect(page.text()).toContain('MySQL: OK')
  expect(page.text()).toContain('Redis: OK')
})

test('names the failing service when the API answers 503', async () => {
  respond.mockImplementation((event) => {
    setResponseStatus(event, 503)
    return { status: 'error', services: { mysql: false, redis: true } }
  })

  const page = await mountPage()

  expect(page.text()).toContain('MySQL: Not answering')
  expect(page.text()).toContain('Redis: OK')
})

test('says the API could not be reached when the proxy gives no health body', async () => {
  respond.mockImplementation((event) => {
    setResponseStatus(event, 502)
    return ''
  })

  const page = await mountPage()

  expect(page.text()).toContain('The API could not be reached.')
})
