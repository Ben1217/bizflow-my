import { mockNuxtImport, mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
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
const customer = { id: customerId, tin_status: 'not_checked', tin_checked_at: null, tin_advice: null, tin_check_obstacle: null, ...fields }
const notConnected = 'Connect this company to MyInvois first.'
const valid = { ...customer, tin_status: 'valid', tin_checked_at: '2026-12-27T02:00:00.000000Z' }
const invalid = { ...valid, tin_status: 'invalid', tin_advice: 'Ask the customer for the latest BRN.' }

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
  checkTin: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(apiPath, { method: 'GET', handler: event => handlers.list(event) })
registerEndpoint(apiPath, { method: 'POST', handler: event => handlers.create(event) })
registerEndpoint(`${apiPath}/${customerId}`, { method: 'GET', handler: event => handlers.show(event) })
registerEndpoint(`${apiPath}/${customerId}`, { method: 'PUT', handler: event => handlers.replace(event) })
registerEndpoint(`${apiPath}/${customerId}`, { method: 'DELETE', handler: event => handlers.remove(event) })
registerEndpoint(`${apiPath}/${customerId}/check-tin`, { method: 'POST', handler: event => handlers.checkTin(event) })

function listOf(data: unknown[], currentPage = 1, lastPage = 1) {
  return { data, meta: { current_page: currentPage, last_page: lastPage, total: data.length } }
}

const mounted: VueWrapper[] = []

async function mountPage(page: typeof ListPage, route: string) {
  const wrapper = await mountSuspended(page, { route })
  mounted.push(wrapper)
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
  // Pages that stay would share the data of the next test.
  mounted.splice(0).forEach(page => page.unmount())
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

test('lists customers with what LHDN said about each TIN', async () => {
  handlers.list.mockReturnValue(listOf([
    customer, { ...valid, id: 'second' }, { ...invalid, id: 'third' }, { ...customer, id: 'other', name: 'Walk-in', is_general_public: true },
  ]))

  const page = await mountPage(ListPage, pagePath)

  const rows = page.findAll('tbody tr').map(row => row.findAll('td').slice(0, 3).map(cell => cell.text()))
  expect(rows).toEqual([
    ['Example Buyer Sdn. Bhd.', 'C2584563200', 'Not checked'],
    ['Example Buyer Sdn. Bhd.', 'C2584563200', 'Matches'],
    ['Example Buyer Sdn. Bhd.', 'C2584563200', 'Does not match'],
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
    return { data: { ...customer, is_general_public: true, tin_check_obstacle: 'LHDN does not check the TIN of the general public.' } }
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

const checkButton = '[aria-labelledby="tin-check-heading"] button'

test('checks a new TIN after saving, and returns to the list when it matches', async () => {
  handlers.checkTin.mockReturnValue({ data: valid })
  const page = await mountPage(NewPage, `${pagePath}/new`)
  expect(page.find('#tin-check-heading').exists()).toBe(false)

  await field(page, 'Name').setValue('Example Buyer')
  await field(page, 'TIN').setValue('C2584563200')
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(pagePath))
  expect(handlers.checkTin).toHaveBeenCalledOnce()
})

test('opens a new customer whose TIN could not be checked, and says why there', async () => {
  handlers.checkTin.mockImplementation(failWith(502, { message: 'LHDN gave no clear answer about the TIN. Try again later.' }))
  const page = await mountPage(NewPage, `${pagePath}/new`)
  await field(page, 'Name').setValue('Example Buyer')
  await page.get('form').trigger('submit')
  await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(`${pagePath}/${customerId}`))
  expect(handlers.create).toHaveBeenCalledOnce()
  page.unmount()

  const opened = await mountPage(EditPage, `${pagePath}/${customerId}`)
  expect(opened.get('[role="alert"]').text()).toContain('LHDN gave no clear answer')
  expect(opened.text()).toContain('The customer is saved.')
  opened.unmount()

  // Only once, and not for the next customer.
  const next = await mountPage(EditPage, `${pagePath}/${customerId}`)
  expect(next.find('[role="alert"]').exists()).toBe(false)
  expect(next.text()).not.toContain('The customer is saved.')
})

test('says that a new customer is saved when its TIN does not match', async () => {
  handlers.checkTin.mockReturnValue({ data: invalid })
  const page = await mountPage(NewPage, `${pagePath}/new`)
  await field(page, 'Name').setValue('Example Buyer')
  await page.get('form').trigger('submit')
  await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(`${pagePath}/${customerId}`))
  page.unmount()

  handlers.show.mockReturnValue({ data: invalid })
  const opened = await mountPage(EditPage, `${pagePath}/${customerId}`)
  expect(opened.text()).toContain('The customer is saved.')
  expect(opened.text()).toContain('Does not match')
  expect(opened.find('[role="alert"]').exists()).toBe(false)
})

test('says why the TIN cannot be checked, instead of showing the button', async () => {
  handlers.show.mockReturnValue({ data: { ...customer, tin_check_obstacle: notConnected } })
  const page = await mountPage(EditPage, `${pagePath}/${customerId}`)

  expect(page.get('[aria-labelledby="tin-check-heading"]').text()).toContain(notConnected)
  expect(page.find(checkButton).exists()).toBe(false)
})

test.each([
  ['TIN', 'C9999999990'],
  ['ID type', 'PASSPORT'],
  ['ID value', '201901234568'],
])('checks again when the %s changes, and stays when it does not match', async (label, value) => {
  handlers.replace.mockImplementation(async event => ({ data: { ...customer, ...await readBody(event) } }))
  handlers.checkTin.mockReturnValue({ data: invalid })
  handlers.show.mockReturnValue({ data: valid })
  const page = await mountPage(EditPage, `${pagePath}/${customerId}`)

  await field(page, label).setValue(value)
  expect(page.get(checkButton).attributes('disabled')).toBeDefined()
  expect(page.text()).toContain('Save the customer to check the new details.')
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(page.text()).toContain('Does not match, checked on'))
  expect(page.text()).toContain('The customer is saved.')
  expect(page.text()).toContain('Ask the customer for the latest BRN.')
  expect(navigate).not.toHaveBeenCalled()
})

test('does not ask LHDN when other details change, or when it cannot be asked', async () => {
  const page = await mountPage(EditPage, `${pagePath}/${customerId}`)
  await field(page, 'City').setValue('Ipoh')
  await page.get('form').trigger('submit')
  await vi.waitFor(() => expect(navigate).toHaveBeenCalledTimes(1))

  handlers.create.mockReturnValue({ data: { ...customer, tin_check_obstacle: notConnected } })
  const created = await mountPage(NewPage, `${pagePath}/new`)
  await created.get('form').trigger('submit')
  await vi.waitFor(() => expect(navigate).toHaveBeenCalledTimes(2))

  expect(navigate).toHaveBeenLastCalledWith(pagePath)
  expect(handlers.checkTin).not.toHaveBeenCalled()
})

test('checks the saved TIN with the button', async () => {
  handlers.checkTin.mockReturnValue({ data: valid })
  const page = await mountPage(EditPage, `${pagePath}/${customerId}`)
  expect(page.text()).toContain('Not checked')

  await page.get(checkButton).trigger('click')

  await vi.waitFor(() => expect(page.text()).toContain('Matches, checked on 27 Dec 2026'))
  expect(handlers.replace).not.toHaveBeenCalled()
  expect(navigate).not.toHaveBeenCalled()
})

test.each([
  [422, { message: 'Wrong.', errors: { tin: ['The TIN or the ID is written in a wrong way.'] } }, 'written in a wrong way'],
  [429, { message: 'Too many TIN checks.' }, 'Too many attempts'],
  [409, { message: 'Connect this company to MyInvois first.' }, 'Connect this company'],
  [503, { message: 'The app cannot ask LHDN about the TIN right now.' }, 'cannot ask LHDN about the TIN right now'],
  [500, { message: 'Server Error' }, 'The TIN could not be checked'],
])('keeps the old result when a check fails with %s', async (status, body, message) => {
  handlers.show.mockReturnValue({ data: valid })
  handlers.checkTin.mockImplementation(failWith(status, body))
  const page = await mountPage(EditPage, `${pagePath}/${customerId}`)

  await page.get(checkButton).trigger('click')

  await vi.waitFor(() => expect(page.get('[role="alert"]').text()).toContain(message))
  expect(page.text()).toContain('Matches, checked on')
})

test('shows no check for the general public', async () => {
  handlers.show.mockReturnValue({ data: { ...customer, is_general_public: true, tin_check_obstacle: 'LHDN does not check the TIN of the general public.' } })

  expect((await mountPage(EditPage, `${pagePath}/${customerId}`)).find('#tin-check-heading').exists()).toBe(false)
})
