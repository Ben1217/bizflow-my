import { mockNuxtImport, mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises } from '@vue/test-utils'
import { getQuery, readBody, type H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import EditPage from '~/pages/companies/[company]/products/[product].vue'
import ListPage from '~/pages/companies/[company]/products/index.vue'
import NewPage from '~/pages/companies/[company]/products/new.vue'
import { errorBeside, failWith, field } from './support'

const { navigate } = vi.hoisted(() => ({ navigate: vi.fn() }))
mockNuxtImport('navigateTo', () => navigate)

const companyPath = '/companies/01k00000000000000000company'
const pagePath = `${companyPath}/products`
const apiPath = `/api${pagePath}`
const productId = '01k0000000000000000product'
const fields = {
  sku: 'CBL-001',
  name: 'Network cable',
  description: 'Cat 6',
  unit_code: 'MTR',
  unit_price: '19.9000',
  default_tax_rate_id: 'rate-2',
  classification_code: '022',
  track_stock: true,
  reorder_level: '10.5000',
}
const product = { id: productId, ...fields }
const listed = {
  id: productId,
  sku: 'CBL-001',
  name: 'Network cable',
  unit_code: 'MTR',
  unit_price: '19.9000',
  default_tax_rate: 'Service Tax 8%',
  track_stock: true,
}

const labels = {
  sku: 'SKU',
  name: 'Name',
  description: 'Description',
  unit_code: 'Unit code',
  unit_price: 'Unit price (RM)',
  default_tax_rate_id: 'Default tax rate',
  classification_code: 'Classification',
  track_stock: 'Track stock',
  reorder_level: 'Reorder level',
}

const handlers = {
  list: vi.fn<(event: H3Event) => unknown>(),
  show: vi.fn<(event: H3Event) => unknown>(),
  create: vi.fn<(event: H3Event) => unknown>(),
  replace: vi.fn<(event: H3Event) => unknown>(),
  remove: vi.fn<(event: H3Event) => unknown>(),
  taxRates: vi.fn<(event: H3Event) => unknown>(),
  movements: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(apiPath, { method: 'GET', handler: event => handlers.list(event) })
registerEndpoint(apiPath, { method: 'POST', handler: event => handlers.create(event) })
registerEndpoint(`${apiPath}/${productId}`, { method: 'GET', handler: event => handlers.show(event) })
registerEndpoint(`${apiPath}/${productId}`, { method: 'PUT', handler: event => handlers.replace(event) })
registerEndpoint(`${apiPath}/${productId}`, { method: 'DELETE', handler: event => handlers.remove(event) })
registerEndpoint(`${apiPath}/${productId}/stock-movements`, { method: 'GET', handler: event => handlers.movements(event) })
registerEndpoint(`/api${companyPath}/tax-rates`, { method: 'GET', handler: event => handlers.taxRates(event) })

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
  Object.values(handlers).forEach(handler => handler.mockReset().mockReturnValue({ data: product }))
  handlers.list.mockReturnValue(listOf([listed]))
  handlers.movements.mockReturnValue({ ...listOf([]), stock_level: '0.0000' })
  // Two pages, because a company can have more tax rates than fit on one.
  handlers.taxRates.mockImplementation(event => Number(getQuery(event).page ?? 1) === 1
    ? listOf([{ id: 'rate-1', name: 'Not Applicable' }], 1, 2)
    : listOf([{ id: 'rate-2', name: 'Service Tax 8%' }], 2, 2))
})

afterEach(() => {
  vi.unstubAllGlobals()
})

test('lists products and shows the price exactly as the server sent it', async () => {
  handlers.list.mockReturnValue(listOf([listed, { ...listed, id: 'other', unit_price: '99999999999.9999', track_stock: false }]))

  const page = await mountPage(ListPage, pagePath)

  const rows = page.findAll('tbody tr').map(row => row.findAll('td').slice(0, 6).map(cell => cell.text()))
  expect(rows).toEqual([
    ['CBL-001', 'Network cable', 'MTR', '19.9000', 'Service Tax 8%', 'Yes'],
    ['CBL-001', 'Network cable', 'MTR', '99999999999.9999', 'Service Tax 8%', 'No'],
  ])
})

test('sends the search and page from the address', async () => {
  let query: unknown
  handlers.list.mockImplementation((event) => {
    query = getQuery(event)
    return listOf([listed], 2, 3)
  })

  const page = await mountPage(ListPage, `${pagePath}?search=cable&page=2`)

  expect(query).toEqual({ search: 'cable', page: '2' })
  expect(page.get('[aria-label="Pages"]').text()).toContain('Page 2 of 3')
})

test.each([
  ['', 'There are no products yet.'],
  ['?search=nothing', 'No product matches this search.'],
])('explains an empty list for "%s"', async (query, message) => {
  handlers.list.mockReturnValue(listOf([]))

  expect((await mountPage(ListPage, pagePath + query)).text()).toContain(message)
})

test('offers another try when the list could not be loaded', async () => {
  handlers.list.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await mountPage(ListPage, pagePath)
  expect(page.get('[role="alert"]').text()).toContain('could not be loaded')

  handlers.list.mockReset().mockReturnValue(listOf([listed]))
  await page.get('section button').trigger('click')

  await vi.waitFor(() => expect(page.text()).toContain('Network cable'))
})

test('deletes a product only after confirmation, then reloads the list', async () => {
  const confirm = vi.fn(() => false)
  vi.stubGlobal('confirm', confirm)
  const page = await mountPage(ListPage, pagePath)
  const button = '[aria-label="Delete Network cable"]'

  await page.get(button).trigger('click')
  await flushPromises()
  expect(handlers.remove).not.toHaveBeenCalled()

  confirm.mockReturnValue(true)
  handlers.list.mockReturnValue(listOf([]))
  await page.get(button).trigger('click')

  await vi.waitFor(() => expect(page.text()).toContain('There are no products yet.'))
  expect(handlers.remove).toHaveBeenCalledOnce()
})

test('suggests unit codes, and leaves room to type a name instead of a code', async () => {
  const page = await mountPage(NewPage, `${pagePath}/new`)

  const unit = field(page, 'Unit code')
  expect(page.find('datalist').exists()).toBe(false)

  await unit.trigger('focusin')
  await vi.waitFor(() => expect(page.get('datalist option[value="KGM"]').text()).toBe('kilogram'), { timeout: 5000 })
  expect(unit.attributes('list')).toBe(page.get('datalist').attributes('id'))
  expect(unit.attributes('maxlength')).toBeUndefined()
})

test('creates a product, sending the price as the text that was typed', async () => {
  let body: unknown
  handlers.create.mockImplementation(async (event) => {
    body = await readBody(event)
    return { data: product }
  })
  const page = await mountPage(NewPage, `${pagePath}/new`)

  await field(page, 'SKU').setValue('NEW-1')
  await field(page, 'Name').setValue('New product')
  await field(page, 'Unit code').setValue('C62')
  await field(page, 'Unit price (RM)').setValue('99999999999.9999')
  await field(page, 'Default tax rate').setValue('rate-1')
  await field(page, 'Classification').setValue('003')
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(pagePath))
  expect(body).toEqual({
    sku: 'NEW-1',
    name: 'New product',
    description: null,
    unit_code: 'C62',
    unit_price: '99999999999.9999',
    default_tax_rate_id: 'rate-1',
    classification_code: '003',
    track_stock: false,
    reorder_level: null,
  })
})

test('edits a product with the same form, sending only the form fields', async () => {
  let body: unknown
  handlers.replace.mockImplementation(async (event) => {
    body = await readBody(event)
    return { data: product }
  })
  const page = await mountPage(EditPage, `${pagePath}/${productId}`)
  expect(field(page, 'Default tax rate').element.value).toBe('rate-2')

  await field(page, 'Name').setValue('Patch cable')
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(pagePath))
  expect(body).toEqual({ ...fields, name: 'Patch cable' })
})

test('offers the tax rates of every page and all classifications', async () => {
  const page = await mountPage(NewPage, `${pagePath}/new`)
  const optionsOf = (label: string) => field(page, label).findAll('option').map(option => option.text())

  expect(optionsOf('Default tax rate')).toEqual(['Choose one', 'Not Applicable', 'Service Tax 8%'])
  expect(optionsOf('Classification')).toHaveLength(46)
  expect(optionsOf('Classification')).toContain('022 - Others')
})

test('hides the reorder level and clears it when stock is not tracked', async () => {
  let body: unknown
  handlers.replace.mockImplementation(async (event) => {
    body = await readBody(event)
    return { data: product }
  })
  const page = await mountPage(EditPage, `${pagePath}/${productId}`)

  await field(page, 'Track stock').setValue(false)
  expect(page.find('#reorder_level').exists()).toBe(false)
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(body).toEqual({ ...fields, track_stock: false, reorder_level: null }))
})

test('offers another try when the tax rates could not be loaded', async () => {
  handlers.taxRates.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await mountPage(NewPage, `${pagePath}/new`)
  expect(page.get('[role="alert"]').text()).toContain('tax rates could not be loaded')
  expect(page.find('form').exists()).toBe(false)

  handlers.taxRates.mockReset().mockReturnValue(listOf([{ id: 'rate-1', name: 'Not Applicable' }]))
  await page.get('section button').trigger('click')

  await vi.waitFor(() => expect(page.find('form').exists()).toBe(true))
})

test('explains why the tax rate list is empty', async () => {
  handlers.taxRates.mockReset().mockReturnValue(listOf([]))

  const page = await mountPage(NewPage, `${pagePath}/new`)

  expect(page.text()).toContain('Add a tax rate first')
})

test.each(Object.entries(labels))('shows a server error for %s beside its own field only', async (name, label) => {
  handlers.replace.mockImplementation(failWith(422, { message: 'Invalid.', errors: { [name]: [`Wrong ${name}.`] } }))
  const page = await mountPage(EditPage, `${pagePath}/${productId}`)

  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(errorBeside(page, label)).toBe(`Wrong ${name}.`))
  expect(page.findAll('[aria-invalid="true"]')).toHaveLength(1)
  expect(navigate).not.toHaveBeenCalled()
})

test('says a product was not found', async () => {
  handlers.show.mockImplementation(failWith(404, { message: 'Not found.' }))

  const page = await mountPage(EditPage, `${pagePath}/${productId}`)

  expect(page.text()).toContain('Product not found.')
  expect(page.find('form').exists()).toBe(false)
})

const movement = {
  id: 'movement-2',
  reason: 'damage',
  quantity: '-2.5000',
  level_after: '7.5000',
  note: 'Water leak',
  user: 'Demo Owner',
  created_at: '2026-12-25T16:30:00.000000Z',
}

test('shows the stock level and history on the product page', async () => {
  handlers.movements.mockReturnValue({
    ...listOf([
      { ...movement, id: 'movement-3', reason: 'sale', quantity: '-1.0000', level_after: '6.5000', note: 'INV-000001' },
      movement,
      { ...movement, id: 'movement-1', reason: 'opening_balance', quantity: '10.0000', level_after: '10.0000', note: null, user: null },
    ]),
    stock_level: '6.5000',
  })

  const page = await mountPage(EditPage, `${pagePath}/${productId}`)

  await vi.waitFor(() => expect(page.text()).toContain('Current level: 6.5 (unit code MTR)'))
  const rows = page.findAll('tbody tr').map(row => row.findAll('td').map(cell => cell.text()))
  expect(rows).toEqual([
    [expect.any(String), 'Sale', '-1', '6.5', 'INV-000001', 'Demo Owner'],
    // Half past midnight on the 26th in Malaysia.
    [expect.stringMatching(/26 Dec.* 2026.*12:30/), 'Damage', '-2.5', '7.5', 'Water leak', 'Demo Owner'],
    [expect.any(String), 'Opening balance', '+10', '10', '–', '–'],
  ])
})

test('says when a product that tracks stock has no history yet', async () => {
  const page = await mountPage(EditPage, `${pagePath}/${productId}`)

  await vi.waitFor(() => expect(page.text()).toContain('No stock changes yet.'))
})

test('leaves out the stock of a product that never tracked it', async () => {
  handlers.show.mockReturnValue({ data: { ...product, track_stock: false, reorder_level: null } })

  const page = await mountPage(EditPage, `${pagePath}/${productId}`)

  await vi.waitFor(() => expect(handlers.movements).toHaveBeenCalled())
  await flushPromises()
  expect(page.text()).not.toContain('Stock history')
})

test('keeps showing the history after tracking is switched off', async () => {
  handlers.show.mockReturnValue({ data: { ...product, track_stock: false, reorder_level: null } })
  handlers.movements.mockReturnValue({ ...listOf([movement]), stock_level: '7.5000' })

  const page = await mountPage(EditPage, `${pagePath}/${productId}`)

  await vi.waitFor(() => expect(page.text()).toContain('Water leak'))
})

test('offers another try when the history could not be loaded, and the form still works', async () => {
  handlers.movements.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await mountPage(EditPage, `${pagePath}/${productId}`)
  await vi.waitFor(() => expect(page.text()).toContain('The stock history could not be loaded.'))
  expect(field(page, 'SKU').element.value).toBe('CBL-001')

  handlers.movements.mockReset().mockReturnValue({ ...listOf([movement]), stock_level: '7.5000' })
  await page.findAll('button').find(button => button.text() === 'Try again')?.trigger('click')

  await vi.waitFor(() => expect(page.text()).toContain('Water leak'))
})
