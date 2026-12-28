import { mockNuxtImport, mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { getHeader, readBody, type H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import InvoicePage from '~/pages/companies/[company]/invoices/[invoice].vue'
import { failWith, field, forceClose, isOpen } from './support'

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
const address = { address_line_2: null, address_line_3: null, postcode: '50480', city: 'Kuala Lumpur', state: '14', country_code: 'MYS' }
const issued = {
  ...draft, number: 'INV-000001', status: 'queued', version: 5, issue_date: '2026-12-27',
  seller: {
    name: 'Syarikat Contoh', tin: 'C2584563222', registration_number: '202001234567', sst_number: null,
    phone: '+60312345678', email: 'jualan@contoh.test', address_line_1: 'Lot 66', ...address,
  },
  buyer: {
    name: 'Kedai Maju', tin: 'C2584563200', sst_number: null, phone: '+60123456789', email: null, address_line_1: '12 Jalan Besar', ...address,
  },
}

const handlers = {
  show: vi.fn<(event: H3Event) => unknown>(),
  create: vi.fn<(event: H3Event) => unknown>(),
  replace: vi.fn<(event: H3Event) => unknown>(),
  issue: vi.fn<(event: H3Event) => unknown>(),
  checkText: vi.fn<(event: H3Event) => unknown>(),
  duplicate: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(apiPath, { method: 'POST', handler: event => handlers.create(event) })
registerEndpoint(`${apiPath}/${invoiceId}`, { method: 'GET', handler: event => handlers.show(event) })
registerEndpoint(`${apiPath}/${invoiceId}`, { method: 'PUT', handler: event => handlers.replace(event) })
registerEndpoint(`${apiPath}/${invoiceId}/issue`, { method: 'POST', handler: event => handlers.issue(event) })
registerEndpoint(`${apiPath}/${invoiceId}/unprintable-text`, { method: 'GET', handler: event => handlers.checkText(event) })
registerEndpoint(`${apiPath}/${invoiceId}/duplicate`, { method: 'POST', handler: event => handlers.duplicate(event) })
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
  await vi.waitFor(() => expect(page.get('dialog').text()).not.toContain('Checking'))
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
  handlers.checkText.mockReset().mockReturnValue({ data: [] })
  handlers.duplicate.mockReset().mockReturnValue({ data: { ...draft, id: 'copy-1' } })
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

test('a company without a connection gets a link to the page where it connects', async () => {
  answerIssue(failWith(422, { message: 'Connect your company to MyInvois first.', errors: {
    connection: ['Connect your company to MyInvois first.'],
  } }))
  const page = await openPage()
  await openDialog(page)

  await button(page, 'Issue invoice').trigger('click')

  await vi.waitFor(() => expect(page.get('dialog [role="alert"]').text()).toContain('Connect your company to MyInvois first.'))
  expect(page.findAll('dialog a').map(link => [link.text(), link.attributes('href')]))
    .toEqual([['Open the MyInvois connection', `${companyPath}/myinvois`]])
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

const unprintable = [
  { field: 'customer.name', message: 'Name of the customer: “நன்றி”' },
  { field: 'lines.0.description', message: 'Line 1, description: “😀”' },
]

test('warns about a TIN that was not checked, and still lets the user issue', async () => {
  handlers.show.mockReturnValue({ data: { ...draft, customer_tin_warning: 'The TIN of this customer was not checked with LHDN.' } })
  const page = await openPage()
  await openDialog(page)

  expect(page.get('dialog').text()).toContain('Warning: The TIN of this customer was not checked with LHDN.')
  expect(page.findAll('dialog a').map(link => link.text())).toEqual(['Open the customer'])

  await button(page, 'Issue anyway').trigger('click')
  await vi.waitFor(() => expect(page.get('h1').text()).toBe('Invoice INV-000001'))
})

test('warns about text that the PDF cannot print, and still lets the user issue', async () => {
  handlers.checkText.mockReturnValue({ data: unprintable })
  const page = await openPage()
  await openDialog(page)

  const warning = page.get('dialog [role="status"]')
  expect(warning.text()).toContain('The PDF cannot print some of the text correctly')
  expect(warning.findAll('li').map(item => item.text())).toEqual(unprintable.map(({ message }) => message))
  expect(page.findAll('dialog a').map(link => link.text())).toEqual(['Open the customer'])
  expect(requests).toEqual([])

  await button(page, 'Issue anyway').trigger('click')
  await vi.waitFor(() => expect(page.get('h1').text()).toBe('Invoice INV-000001'))
})

test('says nothing about the PDF when it can print everything', async () => {
  const page = await openPage()
  await openDialog(page)

  expect(page.get('dialog').text()).not.toContain('PDF')
})

test('cannot issue before the text is checked', async () => {
  let answer: (body: unknown) => void = () => {}
  handlers.checkText.mockImplementation(() => new Promise((resolve) => {
    answer = resolve
  }))
  const page = await openPage()
  await button(page, 'Issue…').trigger('click')
  await vi.waitFor(() => expect(page.get('dialog').text()).toContain('Checking'))

  expect(button(page, 'Issue invoice').attributes('aria-disabled')).toBe('true')
  await button(page, 'Issue invoice').trigger('click')
  await flushPromises()
  expect(requests).toEqual([])

  answer({ data: unprintable })
  await vi.waitFor(() => expect(button(page, 'Issue anyway').attributes('aria-disabled')).toBe('false'))
})

test('says when the text could not be checked, and does not block issuing', async () => {
  handlers.checkText.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await openPage()
  await openDialog(page)

  expect(page.get('dialog [role="status"]').text()).toContain('could not be checked')
  await button(page, 'Issue anyway').trigger('click')
  await vi.waitFor(() => expect(requests).toHaveLength(1))
})

/** Presses the button, and closes the dialog as a second Esc does while the server is still busy. */
async function closeWhileIssuing(answer: (event: H3Event) => unknown) {
  let finish: () => void = () => {}
  answerIssue(async (event) => {
    await new Promise<void>((resolve) => {
      finish = resolve
    })
    return answer(event)
  })
  const page = await openPage()
  await openDialog(page)
  await button(page, 'Issue invoice').trigger('click')
  await vi.waitFor(() => expect(requests).toHaveLength(1))

  await forceClose(page)
  const wasOpen = isOpen(page)
  finish()
  return { page, wasOpen }
}

test('an issued invoice still shows when the browser closes the dialog while it is issued', async () => {
  const { page, wasOpen } = await closeWhileIssuing(() => ({ data: issued }))

  await vi.waitFor(() => expect(page.get('h1').text()).toBe('Invoice INV-000001'))
  expect(wasOpen).toBe(true)
  expect(page.find('dialog').exists()).toBe(false)
})

test('what is missing still shows when the browser closes the dialog while it is issued', async () => {
  const message = 'Add the TIN of the company.'
  const { page } = await closeWhileIssuing(failWith(422, { message, errors: { 'company.tin': [message] } }))

  await vi.waitFor(() => expect(page.get('dialog [role="alert"]').text()).toContain(message))
  expect(isOpen(page)).toBe(true)
  // Nothing is issued any more, so now it may close.
  await forceClose(page)
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
})

test('T-3: a conflict still shows when the browser closes the dialog while it is issued', async () => {
  const { page } = await closeWhileIssuing(failWith(409, { message: 'This invoice was changed somewhere else.', reason: 'stale_version' }))

  await vi.waitFor(() => expect(page.get('dialog').text()).toContain('This invoice was changed somewhere else.'))
  expect(button(page, 'Load the newer version').exists()).toBe(true)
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

test('a newer version that is issued is not opened in the editor', async () => {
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

test('an issued invoice opens without an editor', async () => {
  handlers.show.mockReturnValue({ data: issued })
  const page = await openPage()

  expect(page.get('h1').text()).toBe('Invoice INV-000001')
  expect(page.find('form').exists()).toBe(false)
  expect(page.findAll('input, select, textarea')).toHaveLength(0)
  expect(page.findAll('button').map(item => item.text())).toEqual(['Duplicate'])
  expect(page.text()).toContain('Kedai Maju')
})

function section(page: VueWrapper, heading: string) {
  const match = page.findAll('section section').find(item => item.find('h2').text() === heading)
  if (!match) {
    throw new Error(`No section is called "${heading}".`)
  }
  return match
}

function cells(page: VueWrapper, heading: string) {
  return section(page, heading).findAll('tbody tr').map(row => row.findAll('th, td').map(cell => cell.text()))
}

test('shows all of an issued invoice', async () => {
  handlers.show.mockReturnValue({ data: {
    ...issued,
    payment_terms: '30 days',
    notes: 'Thank you',
    lines: [
      ...issued.lines,
      { ...issued.lines[0], description: 'Export goods', quantity: '2.5000', tax_name: 'Exempt', tax_type_code: 'E', tax_exemption_reason: 'Goods for export' },
    ],
    tax_subtotals: [...issued.tax_subtotals, { tax_type_code: 'E', taxable: '2500.00', tax: '0.00' }],
  } })
  const page = await openPage()

  const seller = section(page, 'Seller').text()
  expect(seller).toContain('Syarikat Contoh')
  expect(seller).toContain('202001234567')
  expect(seller).toContain('50480 Kuala Lumpur')
  const buyer = section(page, 'Buyer').text()
  expect(buyer).toContain('12 Jalan Besar')
  expect(buyer).toContain('C2584563200')
  // What was not filled in is left out.
  expect(buyer).not.toContain('Email')
  expect(buyer).not.toContain('null')

  const [first, second] = cells(page, 'Lines')
  expect(first).toEqual(['1', 'Network cable', '1 MTR', '1,000.00', '0.00', '1,000.00', 'Service Tax 8%', '80.00', '1,080.00'])
  expect(second?.[2]).toBe('2.5 MTR')
  expect(second?.[6]).toContain('Goods for export')
  expect(cells(page, 'Tax by type')).toEqual([
    ['Service Tax', '1,000.00', '80.00'],
    ['Tax exemption', '2,500.00', '0.00'],
  ])
  expect(page.text()).toContain('30 days')
  expect(section(page, 'Notes').text()).toContain('Thank you')
})

test('an issued invoice without notes has no empty section for them', async () => {
  handlers.show.mockReturnValue({ data: issued })
  const page = await openPage()

  expect(page.findAll('h2').map(heading => heading.text())).toEqual(['Seller', 'Buyer', 'Lines', 'Tax by type', 'Total'])
})

test('an issued invoice can be duplicated, and a double click makes only one copy', async () => {
  handlers.show.mockReturnValue({ data: issued })
  const page = await openPage()

  const duplicate = button(page, 'Duplicate')
  duplicate.element.click()
  duplicate.element.click()

  await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(`${pagePath}/copy-1`))
  expect(handlers.duplicate).toHaveBeenCalledOnce()
})

test('says when an issued invoice could not be duplicated', async () => {
  handlers.show.mockReturnValue({ data: issued })
  handlers.duplicate.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await openPage()

  await button(page, 'Duplicate').trigger('click')

  await vi.waitFor(() => expect(page.get('[role="alert"]').text()).toBe('The copy could not be saved. Try again.'))
  expect(navigate).not.toHaveBeenCalled()
})
