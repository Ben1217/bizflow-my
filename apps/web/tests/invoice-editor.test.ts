import { mockNuxtImport, mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { getQuery, readBody, type H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import InvoicePage from '~/pages/companies/[company]/invoices/[invoice].vue'
import { errorBeside, failWith, field } from './support'

const { navigate } = vi.hoisted(() => ({ navigate: vi.fn() }))
mockNuxtImport('navigateTo', () => navigate)

const companyPath = '/companies/01k00000000000000000company'
const pagePath = `${companyPath}/invoices`
const apiPath = `/api${pagePath}`
const invoiceId = '01k0000000000000000invoice'

const cable = {
  id: 'product-1', sku: 'CBL-001', name: 'Network cable', unit_code: 'MTR', unit_price: '19.9000',
  default_tax_rate_id: 'rate-8', default_tax_rate: 'Service Tax 8%', classification_code: '022', track_stock: true,
}
const paper = { ...cable, id: 'product-2', sku: 'PPR-A4', name: 'A4 paper', unit_code: 'RM', unit_price: '14.5000', default_tax_rate_id: 'rate-0' }

const savedLine = {
  product_id: 'product-1', product_sku: 'CBL-001', description: 'Network cable', classification_code: '022', unit_code: 'MTR',
  quantity: '3.0000', unit_price: '19.9000', discount: '0.00', tax_rate_id: 'rate-8',
  tax_name: 'Service Tax 8%', tax_type_code: '02', tax_percentage: '8.00', tax_exemption_reason: null,
  gross: '59.70', taxable: '59.70', tax: '4.78', total: '64.48',
}
const invoice = {
  id: invoiceId, number: null, status: 'draft', version: 4,
  customer_id: 'customer-1', customer_name: 'Kedai Maju', issue_date: null, due_date: '2027-01-31',
  payment_terms: '30 days', notes: 'Thank you', round_to_five_sen: false,
  lines: [savedLine],
  tax_subtotals: [{ tax_type_code: '02', taxable: '59.70', tax: '4.78' }],
  total_excluding_tax: '59.70', total_tax: '4.78', total_including_tax: '64.48', rounding: '0.00', total_payable: '64.48',
  created_at: '2026-12-26T01:00:00.000000Z', updated_at: '2026-12-26T01:00:00.000000Z',
}
const sentLine = {
  product_id: 'product-1', description: 'Network cable', classification_code: '022', unit_code: 'MTR',
  quantity: '3', unit_price: '19.90', discount: '0.00', tax_rate_id: 'rate-8',
}
const sentInvoice = {
  customer_id: 'customer-1', due_date: '2027-01-31', payment_terms: '30 days', notes: 'Thank you',
  round_to_five_sen: false, lines: [sentLine],
}

const handlers = {
  show: vi.fn<(event: H3Event) => unknown>(),
  create: vi.fn<(event: H3Event) => unknown>(),
  replace: vi.fn<(event: H3Event) => unknown>(),
  customers: vi.fn<(event: H3Event) => unknown>(),
  products: vi.fn<(event: H3Event) => unknown>(),
  taxRates: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(apiPath, { method: 'POST', handler: event => handlers.create(event) })
registerEndpoint(`${apiPath}/${invoiceId}`, { method: 'GET', handler: event => handlers.show(event) })
registerEndpoint(`${apiPath}/${invoiceId}`, { method: 'PUT', handler: event => handlers.replace(event) })
registerEndpoint(`/api${companyPath}/customers`, { method: 'GET', handler: event => handlers.customers(event) })
registerEndpoint(`/api${companyPath}/products`, { method: 'GET', handler: event => handlers.products(event) })
registerEndpoint(`/api${companyPath}/tax-rates`, { method: 'GET', handler: event => handlers.taxRates(event) })

function listOf(data: unknown[]) {
  return { data, meta: { current_page: 1, last_page: 1, total: data.length } }
}

let mounted: VueWrapper | undefined

async function openPage(id = 'new') {
  // In the document, because focus only works there.
  const page = await mountSuspended(InvoicePage, { route: `${pagePath}/${id}`, attachTo: document.body })
  mounted = page
  await vi.waitFor(() => expect(page.text()).not.toContain('Loading'))
  await flushPromises()
  return page
}

const lines = (page: VueWrapper) => page.findAll('[role="group"][aria-label^="Line "]')

function cell(page: VueWrapper, line: number, label: string): DOMWrapper<HTMLInputElement> {
  const group = lines(page)[line - 1]
  const match = group?.findAll('label').find(item => item.text() === label)
  if (!group || !match) {
    throw new Error(`Line ${line} has no field "${label}".`)
  }
  return group.get<HTMLInputElement>(`[id="${match.attributes('for')}"]`)
}

const totalOf = (page: VueWrapper, line: number) => lines(page)[line - 1]?.get('.line-total').text()

function totals(page: VueWrapper) {
  const names = page.findAll('dt').map(item => item.text())
  const values = page.findAll('dd').map(item => item.text())
  return Object.fromEntries(names.map((name, index) => [name, values[index]]))
}

const buttonOf = (page: VueWrapper, text: string) => page.findAll('button').find(item => item.text() === text)

/** Types into a picker, waits for the results and takes the first one with Enter. */
async function pick(page: VueWrapper, input: DOMWrapper<HTMLInputElement>, text: string) {
  await input.setValue(text)
  await vi.waitFor(() => expect(page.findAll('[role="option"]').length).toBeGreaterThan(0))
  await input.trigger('keydown', { key: 'Enter' })
  await flushPromises()
}

function captureBody(handler: typeof handlers.create, answer: unknown = invoice) {
  const sent: { body?: unknown } = {}
  handler.mockImplementation(async (event) => {
    sent.body = await readBody(event)
    return { data: answer }
  })
  return sent
}

beforeEach(() => {
  clearNuxtData()
  navigate.mockReset()
  Object.values(handlers).forEach(handler => handler.mockReset().mockReturnValue({ data: invoice }))
  handlers.customers.mockReturnValue(listOf([{ id: 'customer-1', name: 'Kedai Maju' }, { id: 'customer-2', name: 'Kedai Baru' }]))
  handlers.products.mockReturnValue(listOf([cable, paper]))
  handlers.taxRates.mockReturnValue(listOf([
    { id: 'rate-8', name: 'Service Tax 8%', tax_type_code: '02', percentage: '8.00' },
    { id: 'rate-0', name: 'Not Applicable', tax_type_code: '06', percentage: '0.00' },
  ]))
})

afterEach(() => {
  mounted?.unmount()
  mounted = undefined
})

test('creates an invoice and moves to its own address', async () => {
  const sent = captureBody(handlers.create)
  const page = await openPage()

  await pick(page, field(page, 'Customer'), 'kedai')
  await field(page, 'Due date').setValue('2027-01-31')
  await field(page, 'Payment terms').setValue('30 days')
  await field(page, 'Notes').setValue('Thank you')
  await pick(page, cell(page, 1, 'Product'), 'cable')
  await cell(page, 1, 'Quantity').setValue('3')
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(`${pagePath}/${invoiceId}`, { replace: true }))
  expect(sent.body).toEqual(sentInvoice)
  expect(page.text()).toContain('Saved')
})

test('a second save replaces the invoice that the first one created', async () => {
  const page = await openPage()
  await cell(page, 1, 'Description').setValue('Consulting')
  await page.get('form').trigger('submit')
  await vi.waitFor(() => expect(navigate).toHaveBeenCalledOnce())
  await flushPromises()
  const sent = captureBody(handlers.replace, { ...invoice, version: 5 })

  await cell(page, 1, 'Description').setValue('Training')
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(sent.body).toMatchObject({ version: 4, lines: [{ description: 'Training' }] }))
  expect(handlers.create).toHaveBeenCalledOnce()
  expect(navigate).toHaveBeenCalledOnce()
})

test('opens a draft with the amounts of the server and sends its version', async () => {
  // Amounts that the preview would never give, to see where they come from.
  handlers.show.mockReturnValue({ data: { ...invoice, total_payable: '1234.50', lines: [{ ...savedLine, total: '1234.50' }] } })
  const sent = captureBody(handlers.replace, { ...invoice, version: 5, total_payable: '7777.00' })
  const page = await openPage(invoiceId)

  expect(field(page, 'Customer').element.value).toBe('Kedai Maju')
  expect(cell(page, 1, 'Product').element.value).toBe('CBL-001')
  expect(cell(page, 1, 'Quantity').element.value).toBe('3')
  expect(cell(page, 1, 'Unit price').element.value).toBe('19.90')
  expect(totals(page)['Total payable']).toBe('RM 1,234.50')
  expect(totalOf(page, 1)).toBe('1,234.50')

  await field(page, 'Payment terms').setValue('60 days')
  expect(totals(page)['Total payable']).toBe('RM 64.48')
  expect(page.text()).toContain('Not saved')

  await page.get('form').trigger('submit')
  await vi.waitFor(() => expect(totals(page)['Total payable']).toBe('RM 7,777.00'))
  expect(sent.body).toEqual({ ...sentInvoice, payment_terms: '60 days', version: 4 })
})

test('picking a product fills the line, which stays editable', async () => {
  const page = await openPage()

  await pick(page, cell(page, 1, 'Product'), 'cable')

  const values = ['Product', 'Description', 'Unit code', 'Classification', 'Quantity', 'Unit price', 'Discount', 'Tax rate']
    .map(label => cell(page, 1, label).element.value)
  expect(values).toEqual(['CBL-001', 'Network cable', 'MTR', '022', '1', '19.90', '0.00', 'rate-8'])
  expect(document.activeElement).toBe(cell(page, 1, 'Quantity').element)

  await cell(page, 1, 'Description').setValue('Cable for the office')
  await cell(page, 1, 'Unit price').setValue('18')
  expect(cell(page, 1, 'Product').element.value).toBe('CBL-001')
  expect(totalOf(page, 1)).toBe('19.44')
})

test('emptying the product keeps the text but removes the link', async () => {
  const sent = captureBody(handlers.replace)
  const page = await openPage(invoiceId)

  await cell(page, 1, 'Product').setValue('')
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(sent.body).toMatchObject({ lines: [{ ...sentLine, product_id: null }] }))
})

test('previews the totals while typing', async () => {
  const page = await openPage()

  await cell(page, 1, 'Quantity').setValue('3')
  await cell(page, 1, 'Unit price').setValue('19.90')
  await cell(page, 1, 'Tax rate').setValue('rate-8')
  expect(totals(page)).toEqual({
    'Total excluding tax': 'RM 59.70', 'Tax': 'RM 4.78', 'Total including tax': 'RM 64.48', 'Total payable': 'RM 64.48',
  })

  await field(page, 'Round the total to five sen').setValue(true)
  expect(totals(page)).toMatchObject({ 'Rounding': 'RM 0.02', 'Total payable': 'RM 64.50' })

  await cell(page, 1, 'Quantity').setValue('')
  expect(totalOf(page, 1)).toBe('–')
  expect(totals(page)['Total payable']).toBe('–')
})

test('Enter goes to the next line, and adds one after the last', async () => {
  const page = await openPage()
  expect(lines(page)).toHaveLength(1)

  await cell(page, 1, 'Unit price').trigger('keydown', { key: 'Enter' })
  await flushPromises()
  expect(lines(page)).toHaveLength(2)
  expect(document.activeElement).toBe(cell(page, 2, 'Product').element)

  await cell(page, 1, 'Tax rate').trigger('keydown', { key: 'Enter' })
  await flushPromises()
  expect(lines(page)).toHaveLength(2)
  expect(document.activeElement).toBe(cell(page, 2, 'Product').element)
  expect(handlers.create).not.toHaveBeenCalled()
})

test('the up and down arrows stay in the same column', async () => {
  const page = await openPage()
  await buttonOf(page, 'Add line')?.trigger('click')

  await cell(page, 1, 'Quantity').trigger('keydown', { key: 'ArrowDown' })
  await flushPromises()
  expect(document.activeElement).toBe(cell(page, 2, 'Quantity').element)

  await cell(page, 2, 'Quantity').trigger('keydown', { key: 'ArrowDown' })
  await cell(page, 2, 'Quantity').trigger('keydown', { key: 'ArrowUp' })
  await flushPromises()
  expect(document.activeElement).toBe(cell(page, 1, 'Quantity').element)
  expect(lines(page)).toHaveLength(2)
})

test('Alt+Delete and the button remove a line and keep the focus in the list', async () => {
  const page = await openPage()
  await buttonOf(page, 'Add line')?.trigger('click')
  await buttonOf(page, 'Add line')?.trigger('click')
  await cell(page, 1, 'Description').setValue('One')
  await cell(page, 2, 'Description').setValue('Two')
  await cell(page, 3, 'Description').setValue('Three')

  await cell(page, 2, 'Quantity').trigger('keydown', { key: 'Delete', altKey: true })
  await flushPromises()
  expect([1, 2].map(line => cell(page, line, 'Description').element.value)).toEqual(['One', 'Three'])
  expect(document.activeElement).toBe(cell(page, 2, 'Product').element)

  await page.get('[aria-label="Remove line 2"]').trigger('click')
  await flushPromises()
  expect(document.activeElement).toBe(cell(page, 1, 'Product').element)

  await page.get('[aria-label="Remove line 1"]').trigger('click')
  await flushPromises()
  expect(lines(page)).toHaveLength(0)
  expect(document.activeElement).toBe(buttonOf(page, 'Add line')?.element)
})

test('untouched lines are not sent, and errors stay beside their own line', async () => {
  let body: unknown
  handlers.create.mockImplementation(async (event) => {
    body = await readBody(event)
    return failWith(422, { message: 'Invalid.', errors: { 'lines.1.quantity': ['Wrong quantity.'] } })(event)
  })
  const page = await openPage()
  await buttonOf(page, 'Add line')?.trigger('click')
  await buttonOf(page, 'Add line')?.trigger('click')
  await cell(page, 1, 'Description').setValue('One')
  await cell(page, 3, 'Description').setValue('Three')

  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(cell(page, 3, 'Quantity').attributes('aria-invalid')).toBe('true'))
  expect(body).toMatchObject({ lines: [{ description: 'One' }, { description: 'Three' }] })
  expect(page.findAll('[aria-invalid="true"]')).toHaveLength(1)
  expect(page.get('[role="alert"]').text()).toBe('The invoice was not saved. Check the marked fields.')
  await vi.waitFor(() => expect(document.activeElement).toBe(cell(page, 3, 'Quantity').element))

  await page.get('[aria-label="Remove line 2"]').trigger('click')
  expect(cell(page, 2, 'Quantity').attributes('aria-invalid')).toBe('true')
})

test.each([
  ['customer_id', 'Customer'],
  ['due_date', 'Due date'],
  ['payment_terms', 'Payment terms'],
  ['notes', 'Notes'],
  ['round_to_five_sen', 'Round the total to five sen'],
])('shows a server error for %s beside its field', async (name, label) => {
  handlers.replace.mockImplementation(failWith(422, { message: 'Invalid.', errors: { [name]: [`Wrong ${name}.`] } }))
  const page = await openPage(invoiceId)

  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(errorBeside(page, label)).toBe(`Wrong ${name}.`))
})

test('shows an error about all lines together', async () => {
  handlers.replace.mockImplementation(failWith(422, { message: 'Invalid.', errors: { lines: ['The total of this invoice is too large.'] } }))
  const page = await openPage(invoiceId)

  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(page.text()).toContain('The total of this invoice is too large.'))
})

test('explains a conflict and keeps what was typed', async () => {
  const message = 'This invoice was changed somewhere else. Load the newer version to continue.'
  handlers.replace.mockImplementation(failWith(409, { message, reason: 'stale_version' }))
  const page = await openPage(invoiceId)
  await field(page, 'Notes').setValue('My text')

  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(page.get('[role="alert"]').text()).toBe(message))
  expect(field(page, 'Notes').element.value).toBe('My text')
  expect(page.text()).toContain('Not saved')
})

test('text typed during a save is kept and counts as not saved', async () => {
  let answer = (_: unknown) => {}
  handlers.replace.mockImplementation(() => new Promise((resolve) => {
    answer = resolve
  }))
  const page = await openPage(invoiceId)
  await field(page, 'Notes').setValue('First')
  await page.get('form').trigger('submit')
  await vi.waitFor(() => expect(handlers.replace).toHaveBeenCalledOnce())
  // A disabled button would lose the focus in a real browser.
  expect(page.get('[type="submit"]').attributes()).toMatchObject({ 'aria-disabled': 'true' })
  expect(page.get('[type="submit"]').attributes('disabled')).toBeUndefined()

  await field(page, 'Notes').setValue('Second')
  await page.get('form').trigger('submit')
  answer({ data: { ...invoice, version: 5 } })

  await vi.waitFor(() => expect(buttonOf(page, 'Save')).toBeDefined())
  expect(field(page, 'Notes').element.value).toBe('Second')
  expect(page.text()).toContain('Not saved')
  expect(handlers.replace).toHaveBeenCalledOnce()
})

test('the picker works with the keyboard and tells a screen reader what is chosen', async () => {
  let query: unknown
  handlers.products.mockImplementation((event) => {
    query = getQuery(event)
    return listOf([cable, paper])
  })
  const page = await openPage()
  const input = cell(page, 1, 'Product')
  expect(input.attributes()).toMatchObject({ 'role': 'combobox', 'aria-expanded': 'false' })

  await input.setValue('p')
  await vi.waitFor(() => expect(page.findAll('[role="option"]')).toHaveLength(2))
  expect(query).toEqual({ search: 'p' })
  const active = () => page.get(`[id="${input.attributes('aria-activedescendant')}"]`).text()
  expect(input.attributes('aria-expanded')).toBe('true')
  expect(active()).toBe('CBL-001 – Network cable')

  await input.trigger('keydown', { key: 'ArrowDown' })
  expect(active()).toBe('PPR-A4 – A4 paper')
  await input.trigger('keydown', { key: 'ArrowDown' })
  expect(active()).toBe('CBL-001 – Network cable')
  await input.trigger('keydown', { key: 'ArrowUp' })
  await input.trigger('keydown', { key: 'Enter' })

  expect(input.element.value).toBe('PPR-A4')
  expect(input.attributes('aria-expanded')).toBe('false')
  expect(lines(page)).toHaveLength(1)
})

test('leaving a picker without choosing brings the old choice back', async () => {
  const page = await openPage(invoiceId)
  const input = field(page, 'Customer')

  await input.setValue('kedai b')
  await vi.waitFor(() => expect(page.findAll('[role="option"]').length).toBeGreaterThan(0))
  await input.trigger('keydown', { key: 'Escape' })
  expect(input.element.value).toBe('Kedai Maju')
  expect(page.find('[role="option"]').exists()).toBe(false)

  await input.setValue('kedai b')
  await input.trigger('blur')
  expect(input.element.value).toBe('Kedai Maju')
})

test('Enter does nothing while the search still runs', async () => {
  const page = await openPage()
  const input = cell(page, 1, 'Product')

  await input.setValue('cable')
  await input.trigger('keydown', { key: 'Enter' })

  expect(lines(page)).toHaveLength(1)
  expect(cell(page, 1, 'Description').element.value).toBe('')
  await vi.waitFor(() => expect(page.findAll('[role="option"]').length).toBeGreaterThan(0))
})

test('an older search that answers late is ignored', async () => {
  let answerFirst = (_: unknown) => {}
  handlers.products.mockImplementation(event => getQuery(event).search === 'cab'
    ? new Promise((resolve) => {
        answerFirst = resolve
      })
    : listOf([paper]))
  const page = await openPage()
  const input = cell(page, 1, 'Product')

  await input.setValue('cab')
  await vi.waitFor(() => expect(handlers.products).toHaveBeenCalledOnce())
  await input.setValue('paper')
  await vi.waitFor(() => expect(page.findAll('[role="option"]')).toHaveLength(1))
  answerFirst(listOf([cable, cable]))
  await flushPromises()

  expect(page.findAll('[role="option"]').map(option => option.text())).toEqual(['PPR-A4 – A4 paper'])
})

test('the picker says when nothing matches or the search failed', async () => {
  handlers.products.mockReturnValue(listOf([]))
  const page = await openPage()

  await cell(page, 1, 'Product').setValue('consulting')
  await vi.waitFor(() => expect(page.text()).toContain('No product matches. Write it in Description instead.'))

  handlers.products.mockReset().mockImplementation(failWith(500, { message: 'Server Error' }))
  await cell(page, 1, 'Product').setValue('cable')
  await vi.waitFor(() => expect(page.text()).toContain('The search failed. Type again to retry.'))
})

test('says an invoice was not found', async () => {
  handlers.show.mockImplementation(failWith(404, { message: 'Not found.' }))

  const page = await openPage(invoiceId)

  expect(page.text()).toContain('Invoice not found.')
  expect(page.find('form').exists()).toBe(false)
})

test.each(['show', 'taxRates'] as const)('offers another try when loading failed: %s', async (name) => {
  handlers[name].mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await openPage(invoiceId)
  expect(page.get('[role="alert"]').text()).toContain('The invoice could not be loaded.')

  handlers[name].mockReset().mockReturnValue(name === 'show' ? { data: invoice } : listOf([]))
  await buttonOf(page, 'Try again')?.trigger('click')

  await vi.waitFor(() => expect(page.find('form').exists()).toBe(true))
})
