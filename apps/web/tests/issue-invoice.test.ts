import { mockNuxtImport, mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { getHeader, readBody, type H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import InvoicePage from '~/pages/companies/[company]/invoices/[invoice].vue'
import { failWith, field } from './support'

const { navigate } = vi.hoisted(() => ({ navigate: vi.fn() }))
mockNuxtImport('navigateTo', () => navigate)

const companyPath = '/companies/01k00000000000000000company'
const pagePath = `${companyPath}/invoices`
const apiPath = `/api${pagePath}`
const invoiceId = '01k0000000000000000invoice'

const draft = {
  id: invoiceId, number: null, status: 'draft', version: 4,
  customer_id: 'customer-1', customer_name: 'Kedai Maju', issue_date: null, due_date: '2027-01-31',
  payment_terms: null, notes: null, round_to_five_sen: false,
  lines: [{
    product_id: 'product-1', product_sku: 'CBL-001', description: 'Network cable', classification_code: '022', unit_code: 'MTR',
    quantity: '1.0000', unit_price: '1000.0000', discount: '0.00', tax_rate_id: 'rate-8',
    tax_name: 'Service Tax 8%', tax_type_code: '02', tax_percentage: '8.00', tax_exemption_reason: null,
    gross: '1000.00', taxable: '1000.00', tax: '80.00', total: '1080.00',
  }],
  tax_subtotals: [{ tax_type_code: '02', taxable: '1000.00', tax: '80.00' }],
  total_excluding_tax: '1000.00', total_tax: '80.00', total_including_tax: '1080.00', rounding: '0.00', total_payable: '1080.00',
  created_at: '2026-12-26T01:00:00.000000Z', updated_at: '2026-12-26T01:00:00.000000Z',
}
const issued = { ...draft, number: 'INV-000001', status: 'queued', version: 5, issue_date: '2026-12-27' }

const handlers = {
  show: vi.fn<(event: H3Event) => unknown>(),
  create: vi.fn<(event: H3Event) => unknown>(),
  replace: vi.fn<(event: H3Event) => unknown>(),
  issue: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(apiPath, { method: 'POST', handler: event => handlers.create(event) })
registerEndpoint(`${apiPath}/${invoiceId}`, { method: 'GET', handler: event => handlers.show(event) })
registerEndpoint(`${apiPath}/${invoiceId}`, { method: 'PUT', handler: event => handlers.replace(event) })
registerEndpoint(`${apiPath}/${invoiceId}/issue`, { method: 'POST', handler: event => handlers.issue(event) })
registerEndpoint(`/api${companyPath}/tax-rates`, {
  method: 'GET',
  handler: () => ({
    data: [{ id: 'rate-8', name: 'Service Tax 8%', tax_type_code: '02', percentage: '8.00' }],
    meta: { current_page: 1, last_page: 1, total: 1 },
  }),
})

let mounted: VueWrapper | undefined
// What the server received, in order.
let requests: { key: string | undefined, body: unknown }[]

async function openPage(id = invoiceId) {
  // In the document, because focus only works there.
  const page = await mountSuspended(InvoicePage, { route: `${pagePath}/${id}`, attachTo: document.body })
  mounted = page
  await vi.waitFor(() => expect(page.text()).not.toContain('Loading'))
  await flushPromises()
  return page
}

function button(page: VueWrapper, text: string) {
  const match = page.findAll('button').find(item => item.text() === text)
  if (!match) {
    throw new Error(`No button says "${text}".`)
  }
  return match
}

async function openDialog(page: VueWrapper) {
  await button(page, 'Issue…').trigger('click')
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(true))
}

/** Records each request, and then answers it. */
function answerIssue(answer: (event: H3Event) => unknown) {
  handlers.issue.mockImplementation(async (event) => {
    requests.push({ key: getHeader(event, 'Idempotency-Key'), body: await readBody(event) })
    return answer(event)
  })
}

beforeEach(() => {
  clearNuxtData()
  navigate.mockReset()
  requests = []
  handlers.show.mockReset().mockReturnValue({ data: draft })
  handlers.create.mockReset().mockReturnValue({ data: draft })
  handlers.replace.mockReset().mockReturnValue({ data: { ...draft, version: 5 } })
  handlers.issue.mockReset()
  answerIssue(() => ({ data: issued }))
})

afterEach(() => {
  mounted?.unmount()
  mounted = undefined
})

test('asks first, and shows what will be issued', async () => {
  const page = await openPage()
  await openDialog(page)

  const dialog = page.get('dialog')
  expect(dialog.attributes('open')).toBeDefined()
  expect(dialog.text()).toContain('Kedai Maju')
  expect(dialog.text()).toContain('RM 1,080.00')
  expect(dialog.text()).toContain('cannot be undone')
  expect(handlers.replace).not.toHaveBeenCalled()

  await button(page, 'Cancel').trigger('click')
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
  expect(requests).toEqual([])
})

test('issues the invoice and then shows it without the editor', async () => {
  const page = await openPage()
  await openDialog(page)

  await button(page, 'Issue invoice').trigger('click')

  await vi.waitFor(() => expect(page.get('h1').text()).toBe('Invoice INV-000001'))
  expect(requests).toEqual([{ key: expect.stringMatching(/^[0-9a-f-]{36}$/), body: { version: 4 } }])
  expect(page.find('form').exists()).toBe(false)
  expect(page.find('dialog').exists()).toBe(false)
  expect(page.text()).toContain('Queued')
  expect(page.text()).toContain('27 Dec 2026')
  expect(page.text()).toContain('RM 1,080.00')
  // The button that had the focus is gone, so a screen reader has to be told where it is now.
  expect(document.activeElement?.textContent).toContain('This invoice is issued')
})

test('saves the last changes first, and issues that version', async () => {
  const page = await openPage()
  await field(page, 'Notes').setValue('Last words')
  await openDialog(page)

  expect(handlers.replace).toHaveBeenCalledOnce()
  await button(page, 'Issue invoice').trigger('click')
  await vi.waitFor(() => expect(requests).toEqual([expect.objectContaining({ body: { version: 5 } })]))
})

test('a new invoice is created first', async () => {
  const page = await openPage('new')
  await field(page, 'Notes').setValue('New')
  await openDialog(page)

  expect(handlers.create).toHaveBeenCalledOnce()
  await button(page, 'Issue invoice').trigger('click')
  await vi.waitFor(() => expect(page.get('h1').text()).toBe('Invoice INV-000001'))
})

test('does not open when the last changes could not be saved', async () => {
  handlers.replace.mockImplementation(failWith(422, { message: 'Invalid.', errors: { notes: ['Wrong notes.'] } }))
  const page = await openPage()
  await field(page, 'Notes').setValue('Bad')

  await button(page, 'Issue…').trigger('click')

  await vi.waitFor(() => expect(page.get('[role="alert"]').text()).toContain('was not saved'))
  await flushPromises()
  expect(page.find('dialog').exists()).toBe(false)
  expect(document.activeElement).toBe(field(page, 'Notes').element)
})

test('waits for a save that is already running, and then opens', async () => {
  let answer: (body: unknown) => void = () => {}
  handlers.replace.mockImplementation(() => new Promise((resolve) => {
    answer = resolve
  }))
  const page = await openPage()
  await field(page, 'Notes').setValue('Slow')
  await page.get('form').trigger('submit')
  await vi.waitFor(() => expect(handlers.replace).toHaveBeenCalledOnce())

  await button(page, 'Issue…').trigger('click')
  await flushPromises()
  expect(page.find('dialog').exists()).toBe(false)
  answer({ data: { ...draft, version: 5 } })

  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(true))
  expect(handlers.replace).toHaveBeenCalledOnce()
})

test('T-2: lists everything that is missing, with links to where it can be added', async () => {
  answerIssue(failWith(422, { message: 'Add the TIN of your company. (and 2 more errors)', errors: {
    'company.tin': ['Add the TIN of your company.'],
    'customer.phone': ['Add the phone of the customer.'],
    'lines.0.description': ['Line 1: add a description.'],
  } }))
  const page = await openPage()
  await openDialog(page)

  await button(page, 'Issue invoice').trigger('click')

  await vi.waitFor(() => expect(page.findAll('dialog li').map(item => item.text())).toEqual([
    'Add the TIN of your company.', 'Add the phone of the customer.', 'Line 1: add a description.',
  ]))
  expect(page.get('dialog [role="alert"]').text()).toContain('was not issued')
  expect(page.findAll('dialog a').map(link => [link.text(), link.attributes('href')])).toEqual([
    ['Open the company profile', `${companyPath}/profile`],
    ['Open the customer', `${companyPath}/customers/customer-1`],
  ])
  expect(page.find('form').exists()).toBe(true)
})

test('links only to the pages where something is missing', async () => {
  answerIssue(failWith(422, { message: 'Invalid.', errors: { 'lines.0.quantity': ['Line 1: There is not enough stock.'] } }))
  const page = await openPage()
  await openDialog(page)

  await button(page, 'Issue invoice').trigger('click')

  await vi.waitFor(() => expect(page.get('dialog li').text()).toContain('not enough stock'))
  expect(page.find('dialog a').exists()).toBe(false)
})

test('T-4: every attempt for this invoice sends the same key', async () => {
  answerIssue(failWith(500, { message: 'Server Error' }))
  const page = await openPage()
  await openDialog(page)
  await button(page, 'Issue invoice').trigger('click')
  await vi.waitFor(() => expect(page.get('dialog [role="alert"]').text()).toContain('could not be issued'))

  await button(page, 'Cancel').trigger('click')
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
  answerIssue(() => ({ data: issued }))
  await openDialog(page)
  await button(page, 'Issue invoice').trigger('click')

  await vi.waitFor(() => expect(page.get('h1').text()).toBe('Invoice INV-000001'))
  expect(requests).toHaveLength(2)
  expect(requests[1]?.key).toBe(requests[0]?.key)
})

test('T-4: a double click sends one request, and the dialog stays open meanwhile', async () => {
  let answer: (body: unknown) => void = () => {}
  answerIssue(() => new Promise((resolve) => {
    answer = resolve
  }))
  const page = await openPage()
  await openDialog(page)

  const confirm = button(page, 'Issue invoice')
  confirm.element.click()
  confirm.element.click()
  await vi.waitFor(() => expect(requests).toHaveLength(1))
  await flushPromises()

  expect(requests).toHaveLength(1)
  const escape = new Event('cancel', { cancelable: true })
  page.get('dialog').element.dispatchEvent(escape)
  expect(escape.defaultPrevented).toBe(true)
  answer({ data: issued })
  await vi.waitFor(() => expect(page.get('h1').text()).toBe('Invoice INV-000001'))
})

test('T-3: when the draft changed somewhere else, it offers the newer version', async () => {
  answerIssue(failWith(409, { message: 'This invoice was changed somewhere else.', reason: 'stale_version' }))
  const page = await openPage()
  await openDialog(page)
  await button(page, 'Issue invoice').trigger('click')

  await vi.waitFor(() => expect(page.get('dialog').text()).toContain('This invoice was changed somewhere else.'))
  handlers.show.mockReturnValue({ data: { ...draft, version: 9, notes: 'Their text' } })
  await button(page, 'Load the newer version').trigger('click')

  await vi.waitFor(() => expect(field(page, 'Notes').element.value).toBe('Their text'))
  expect(page.find('dialog').exists()).toBe(false)
})

test('T-5: a newer version that is issued is not opened in the editor', async () => {
  handlers.replace.mockImplementation(failWith(409, { message: 'This invoice is no longer a draft.', reason: 'not_draft' }))
  const page = await openPage()
  await field(page, 'Notes').setValue('Too late')
  await page.get('form').trigger('submit')
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(true))
  handlers.show.mockReturnValue({ data: issued })

  await button(page, 'Load the newer version').trigger('click')

  await vi.waitFor(() => expect(page.get('h1').text()).toBe('Invoice INV-000001'))
  expect(page.find('form').exists()).toBe(false)
})

test('T-5: an issued invoice opens without an editor', async () => {
  handlers.show.mockReturnValue({ data: issued })
  const page = await openPage()

  expect(page.get('h1').text()).toBe('Invoice INV-000001')
  expect(page.find('form').exists()).toBe(false)
  expect(page.findAll('button')).toHaveLength(0)
  expect(page.text()).toContain('Kedai Maju')
})
