import { mockNuxtImport, mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises } from '@vue/test-utils'
import { getQuery, readBody, type H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import EditPage from '~/pages/companies/[company]/customers/[customer].vue'
import ListPage from '~/pages/companies/[company]/customers/index.vue'
import NewPage from '~/pages/companies/[company]/customers/new.vue'
import { errorBeside, failWith, field } from './support'

const { navigate } = vi.hoisted(() => ({ navigate: vi.fn() }))
mockNuxtImport('navigateTo', () => navigate)

const pagePath = '/companies/01k00000000000000000company/customers'
const apiPath = `/api${pagePath}`
const customerId = '01k000000000000000customer'
const fields = {
  name: 'Example Buyer Sdn. Bhd.',
  tin: 'C2584563200',
  id_type: 'BRN',
  id_value: '202001234567',
  sst_number: null,
  phone: '+60 3-1234 5678',
  email: 'buyer@example.test',
  address_line_1: '1 Example Street',
  address_line_2: null,
  address_line_3: null,
  postcode: '50000',
  city: 'Kuala Lumpur',
  state: 'Kuala Lumpur',
  country_code: 'MYS',
  is_general_public: false,
}
const customer = { id: customerId, tin_status: 'not_checked', ...fields }

const labels = {
  name: 'Name',
  tin: 'TIN',
  id_type: 'ID type',
  id_value: 'ID value',
  sst_number: 'SST number',
  phone: 'Phone',
  email: 'Email',
  address_line_1: 'Address line 1',
  address_line_2: 'Address line 2',
  address_line_3: 'Address line 3',
  postcode: 'Postcode',
  city: 'City',
  state: 'State',
  country_code: 'Country code',
  is_general_public: 'General public',
}

const handlers = {
  list: vi.fn<(event: H3Event) => unknown>(),
  show: vi.fn<(event: H3Event) => unknown>(),
  create: vi.fn<(event: H3Event) => unknown>(),
  replace: vi.fn<(event: H3Event) => unknown>(),
  remove: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(apiPath, { method: 'GET', handler: event => handlers.list(event) })
registerEndpoint(apiPath, { method: 'POST', handler: event => handlers.create(event) })
registerEndpoint(`${apiPath}/${customerId}`, { method: 'GET', handler: event => handlers.show(event) })
registerEndpoint(`${apiPath}/${customerId}`, { method: 'PUT', handler: event => handlers.replace(event) })
registerEndpoint(`${apiPath}/${customerId}`, { method: 'DELETE', handler: event => handlers.remove(event) })

function listOf(data: unknown[], currentPage = 1, lastPage = 1) {
  return { data, meta: { current_page: currentPage, last_page: lastPage, total: data.length } }
}

async function mountPage(page: typeof ListPage, route: string) {
  const wrapper = await mountSuspended(page, { route })
  await vi.waitFor(() => expect(wrapper.text()).not.toContain('Loading'))
  await flushPromises()
  return wrapper
}

beforeEach(() => {
  clearNuxtData()
  navigate.mockReset()
  Object.values(handlers).forEach(handler => handler.mockReset().mockReturnValue({ data: customer }))
  handlers.list.mockReturnValue(listOf([customer]))
})

afterEach(() => {
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

test('lists customers and marks each TIN as not checked', async () => {
  handlers.list.mockReturnValue(listOf([customer, { ...customer, id: 'other', name: 'Walk-in', is_general_public: true }]))

  const page = await mountPage(ListPage, pagePath)

  const rows = page.findAll('tbody tr').map(row => row.findAll('td').slice(0, 3).map(cell => cell.text()))
  expect(rows).toEqual([
    ['Example Buyer Sdn. Bhd.', 'C2584563200', 'Not checked'],
    ['Walk-in (general public)', 'C2584563200', 'Not checked'],
  ])
})

test('sends the search and page from the address, and keeps the search in the page links', async () => {
  let query: unknown
  handlers.list.mockImplementation((event) => {
    query = getQuery(event)
    return listOf([customer], 2, 3)
  })

  const page = await mountPage(ListPage, `${pagePath}?search=buyer&page=2`)

  expect(query).toEqual({ search: 'buyer', page: '2' })
  expect(page.get<HTMLInputElement>('#search').element.value).toBe('buyer')
  const next = page.get('[aria-label="Pages"]').findAll('a').at(-1)
  expect(next?.attributes('href')).toBe(`${pagePath}?search=buyer&page=3`)
})

test('waits for a pause in typing, then searches from the first page', async () => {
  const page = await mountPage(ListPage, `${pagePath}?page=2`)
  vi.useFakeTimers()

  await page.get('#search').setValue('al')
  await page.get('#search').setValue('alpha')
  expect(navigate).not.toHaveBeenCalled()
  vi.advanceTimersByTime(300)

  expect(navigate).toHaveBeenCalledOnce()
  expect(navigate).toHaveBeenCalledWith({ query: { search: 'alpha', page: undefined } }, { replace: true })
})

test('goes back to the last page when the current one is empty', async () => {
  handlers.list.mockReturnValue(listOf([], 3, 2))

  await mountPage(ListPage, `${pagePath}?page=3`)

  expect(navigate).toHaveBeenCalledWith({ query: { page: 2 } }, { replace: true })
})

test.each([
  ['', 'There are no customers yet.'],
  ['?search=nobody', 'No customer matches this search.'],
])('explains an empty list for "%s"', async (query, message) => {
  handlers.list.mockReturnValue(listOf([]))

  expect((await mountPage(ListPage, pagePath + query)).text()).toContain(message)
})

test('offers another try when the list could not be loaded', async () => {
  handlers.list.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await mountPage(ListPage, pagePath)
  expect(page.get('[role="alert"]').text()).toContain('could not be loaded')

  handlers.list.mockReset().mockReturnValue(listOf([customer]))
  await page.get('section button').trigger('click')

  await vi.waitFor(() => expect(page.text()).toContain('Example Buyer'))
})

test('deletes a customer only after confirmation, then reloads the list', async () => {
  const confirm = vi.fn(() => false)
  vi.stubGlobal('confirm', confirm)
  const page = await mountPage(ListPage, pagePath)
  const button = '[aria-label="Delete Example Buyer Sdn. Bhd."]'

  await page.get(button).trigger('click')
  await flushPromises()
  expect(handlers.remove).not.toHaveBeenCalled()

  confirm.mockReturnValue(true)
  handlers.list.mockReturnValue(listOf([]))
  await page.get(button).trigger('click')

  await vi.waitFor(() => expect(page.text()).toContain('There are no customers yet.'))
  expect(handlers.remove).toHaveBeenCalledOnce()
})

test('says when a customer could not be deleted', async () => {
  vi.stubGlobal('confirm', () => true)
  handlers.remove.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await mountPage(ListPage, pagePath)

  await page.get('[aria-label="Delete Example Buyer Sdn. Bhd."]').trigger('click')

  await vi.waitFor(() => expect(page.get('[role="alert"]').text()).toContain('could not be deleted'))
  expect(page.text()).toContain('Example Buyer')
})

test('creates a customer and returns to the list', async () => {
  let body: unknown
  handlers.create.mockImplementation(async (event) => {
    body = await readBody(event)
    return { data: customer }
  })
  const page = await mountPage(NewPage, `${pagePath}/new`)

  await field(page, 'Name').setValue('Walk-in')
  await field(page, 'General public').setValue(true)
  await field(page, 'ID type').setValue('NRIC')
  await field(page, 'ID value').setValue('900101015555')
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(pagePath))
  const empty = Object.fromEntries(Object.keys(fields).map(name => [name, null]))
  expect(body).toEqual({
    ...empty, name: 'Walk-in', is_general_public: true, id_type: 'NRIC', id_value: '900101015555',
  })
})

test('edits a customer with the same form, sending only the form fields', async () => {
  let body: unknown
  handlers.replace.mockImplementation(async (event) => {
    body = await readBody(event)
    return { data: customer }
  })
  const page = await mountPage(EditPage, `${pagePath}/${customerId}`)
  expect(field(page, 'ID value').element.value).toBe('202001234567')

  await field(page, 'City').setValue('Ipoh')
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(pagePath))
  expect(body).toEqual({ ...fields, city: 'Ipoh' })
})

test.each(Object.entries(labels))('shows a server error for %s beside its own field only', async (name, label) => {
  handlers.replace.mockImplementation(failWith(422, { message: 'Invalid.', errors: { [name]: [`Wrong ${name}.`] } }))
  const page = await mountPage(EditPage, `${pagePath}/${customerId}`)

  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(errorBeside(page, label)).toBe(`Wrong ${name}.`))
  expect(page.findAll('[aria-invalid="true"]')).toHaveLength(1)
  expect(page.get('[role="alert"]').text()).toContain('Check the marked fields')
  expect(navigate).not.toHaveBeenCalled()
})

test('says a customer was not found', async () => {
  handlers.show.mockImplementation(failWith(404, { message: 'Not found.' }))

  const page = await mountPage(EditPage, `${pagePath}/${customerId}`)

  expect(page.text()).toContain('Customer not found.')
  expect(page.find('form').exists()).toBe(false)
})
