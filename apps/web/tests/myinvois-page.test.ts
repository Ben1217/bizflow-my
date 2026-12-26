import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { readBody, setResponseStatus, type H3Event } from 'h3'
import { beforeEach, expect, test, vi } from 'vitest'
import MyInvoisPage from '~/pages/companies/[company]/myinvois.vue'
import { errorBeside, failWith, field, isOpen } from './support'

const pagePath = '/companies/01k00000000000000000company/myinvois'
const apiPath = `/api${pagePath}-connection`
const connection = { client_id_ending: 'abcd', last_verified_at: '2026-12-27T02:00:00.000000Z' }
const details = { client_id: 'client-id-abcd', client_secret_1: 'first', client_secret_2: 'second' }

const handlers = {
  show: vi.fn<(event: H3Event) => unknown>(),
  save: vi.fn<(event: H3Event) => unknown>(),
  remove: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(apiPath, { method: 'GET', handler: event => handlers.show(event) })
registerEndpoint(apiPath, { method: 'PUT', handler: event => handlers.save(event) })
registerEndpoint(apiPath, { method: 'DELETE', handler: event => handlers.remove(event) })

async function openPage() {
  const page = await mountSuspended(MyInvoisPage, { route: pagePath, attachTo: document.body })
  await vi.waitFor(() => expect(page.text()).not.toContain('Loading'))
  return page
}

const button = (page: VueWrapper, label: string) => page.findAll('button').find(item => item.text() === label)!

async function submit(page: VueWrapper) {
  await field(page, 'Client ID').setValue(details.client_id)
  await field(page, 'Client secret 1').setValue(details.client_secret_1)
  await field(page, 'Client secret 2').setValue(details.client_secret_2)
  await page.get('form').trigger('submit')
}

beforeEach(() => {
  document.body.innerHTML = ''
  clearNuxtData()
  handlers.show.mockReset().mockReturnValue({ data: null })
  handlers.save.mockReset().mockReturnValue({ data: connection })
  handlers.remove.mockReset().mockImplementation((event) => {
    setResponseStatus(event, 204)
    return null
  })
})

test('connects a company, and then shows only the end of the client ID', async () => {
  let body: unknown
  handlers.save.mockImplementation(async (event) => {
    body = await readBody(event)
    return { data: connection }
  })
  const page = await openPage()
  expect(page.text()).toContain('Not connected')
  await submit(page)

  await vi.waitFor(() => expect(page.text()).toContain('ends in abcd'))
  expect(body).toEqual(details)
  expect(page.get('[role="status"]').text()).toBe('Connected to MyInvois.')
  expect(page.text()).toMatch(/27 Dec 2026.*10:00/)
  expect(page.find('form').exists()).toBe(false)
})

test('hides the secrets while they are typed, and keeps the browser from saving them', async () => {
  const page = await openPage()

  for (const label of ['Client secret 1', 'Client secret 2']) {
    expect(field(page, label).attributes()).toMatchObject({ type: 'password', autocomplete: 'new-password' })
  }
})

test('shows what LHDN refused beside its field, and keeps the input', async () => {
  handlers.save.mockImplementation(failWith(422, { message: 'x', errors: { client_secret_2: ['LHDN did not accept this client secret.'] } }))
  const page = await openPage()
  await submit(page)

  await vi.waitFor(() => expect(errorBeside(page, 'Client secret 2')).toBe('LHDN did not accept this client secret.'))
  expect(field(page, 'Client ID').element.value).toBe(details.client_id)
})

test.each([
  [502, 'LHDN could not be reached, so nothing was saved. Try again later.', 'LHDN could not be reached, so nothing was saved. Try again later.'],
  [429, 'Too Many Attempts.', 'Too many attempts. Wait a minute and try again.'],
  [500, 'Server Error', 'The connection could not be saved. Try again.'],
])('says what went wrong for status %i', async (status, message, shown) => {
  handlers.save.mockImplementation(failWith(status, { message }))
  const page = await openPage()
  await submit(page)

  await vi.waitFor(() => expect(page.get('[role="alert"]').text()).toBe(shown))
})

test('replaces the details with an empty form, which can be cancelled', async () => {
  handlers.show.mockReturnValue({ data: connection })
  const page = await openPage()

  await button(page, 'Replace details').trigger('click')
  expect(field(page, 'Client ID').element.value).toBe('')
  await button(page, 'Cancel').trigger('click')
  expect(page.text()).toContain('ends in abcd')

  await button(page, 'Replace details').trigger('click')
  await submit(page)
  await vi.waitFor(() => expect(page.find('form').exists()).toBe(false))
  expect(handlers.save).toHaveBeenCalledOnce()
})

test('asks before it disconnects', async () => {
  handlers.show.mockReturnValue({ data: connection })
  const page = await openPage()

  await button(page, 'Disconnect…').trigger('click')
  expect(isOpen(page)).toBe(true)
  await button(page, 'Cancel').trigger('click')
  await flushPromises()
  expect(handlers.remove).not.toHaveBeenCalled()

  await button(page, 'Disconnect…').trigger('click')
  await button(page, 'Disconnect').trigger('click')
  await vi.waitFor(() => expect(page.text()).toContain('Not connected'))
  expect(handlers.remove).toHaveBeenCalledOnce()
  expect(page.get('[role="status"]').text()).toBe('Disconnected from MyInvois.')
})

test('stays connected when disconnecting fails', async () => {
  handlers.show.mockReturnValue({ data: connection })
  handlers.remove.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await openPage()

  await button(page, 'Disconnect…').trigger('click')
  await button(page, 'Disconnect').trigger('click')

  await vi.waitFor(() => expect(page.get('dialog [role="alert"]').text()).toBe('The connection could not be removed. Try again.'))
  expect(page.text()).toContain('ends in abcd')
})

test('offers another try when the page could not be loaded', async () => {
  handlers.show.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await openPage()
  expect(page.get('[role="alert"]').text()).toBe('The connection could not be loaded.')

  handlers.show.mockReturnValue({ data: null })
  await button(page, 'Try again').trigger('click')
  await vi.waitFor(() => expect(page.text()).toContain('Not connected'))
})
