import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { getHeader, readBody, type H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import InvoicePage from '~/pages/companies/[company]/invoices/[invoice].vue'
import { errorBeside, failWith, field, forceClose, isOpen } from './support'

const companyPath = '/companies/01k00000000000000000company'
const pagePath = `${companyPath}/invoices/01k0000000000000000invoice`
const apiPath = `/api${pagePath}`

const party = {
  name: 'Kedai Maju', tin: 'C2584563200', sst_number: null, phone: '+60123456789', email: null, address_line_1: '12 Jalan Besar',
  address_line_2: null, address_line_3: null, postcode: '50480', city: 'Kuala Lumpur', state: '14', country_code: 'MYS',
}
const cable = {
  product_id: 'product-1', product_sku: 'CBL-001', description: 'Network cable', classification_code: '022', unit_code: 'MTR',
  quantity: '5.0000', unit_price: '10.0000', discount: '0.00', tax_rate_id: 'rate-8',
  tax_name: 'Service tax 8%', tax_type_code: '02', tax_percentage: '8.00', tax_exemption_reason: null,
  gross: '50.00', taxable: '50.00', tax: '4.00', total: '54.00',
}
const installation = { ...cable, product_id: null, product_sku: null, description: 'Installation', quantity: '1.0000', unit_price: '50.0000' }
const lhdn = {
  is_connected: true, uuid: 'F9D425P6DS7D8IU', submitted_at: '2026-12-29T02:00:00.000000Z', validated_at: null, validation_link: null,
  errors: [{ code: 'CV317', message: 'Buyer TIN is wrong' }], problem: null, retry_at: null, attention: null,
}
const invoice = {
  id: '01k0000000000000000invoice', number: 'INV-000012', status: 'invalid', version: 3, customer_id: 'customer-1', customer_name: 'Kedai Maju',
  issue_date: '2026-12-20', due_date: '2027-01-19', payment_terms: '30 days', notes: null, round_to_five_sen: false,
  seller: party, buyer: party, lines: [cable, installation], tax_subtotals: [{ tax_type_code: '02', taxable: '100.00', tax: '8.00' }],
  total_excluding_tax: '100.00', total_tax: '8.00', total_including_tax: '108.00', rounding: '0.00', total_payable: '108.00',
  payment_status: 'unpaid', amount_paid: '0.00', balance: '108.00', payments: [], lhdn,
}
const corrected = { ...invoice, status: 'queued', version: 4, lhdn: { ...lhdn, uuid: null, errors: [] } }

const preview = {
  total_excluding_tax: '100.00', total_tax: '8.00', total_including_tax: '108.00', rounding: '0.00', total_payable: '108.00', tax_subtotals: [],
  changes: [] as unknown[], lines: [] as unknown[], is_reordered: false, stock: [] as unknown[], saved_taxes: [] as unknown[],
  newer_details: { customer: [] as string[], company: [] as string[] }, problems: {} as Record<string, string[]> | [], warnings: [] as unknown[],
}
const sentLine = {
  product_id: 'product-1', description: 'Network cable', classification_code: '022', unit_code: 'MTR', quantity: '5', unit_price: '10.00', discount: '0.00',
  tax_rate_id: null, saved_line: 1, keeps_saved_tax: true,
}
const unchanged = {
  version: 3, customer_id: 'customer-1', customer_details: 'saved', company_details: 'saved', due_date: '2027-01-19', payment_terms: '30 days',
  notes: null, round_to_five_sen: false,
  lines: [sentLine, { ...sentLine, product_id: null, description: 'Installation', quantity: '1', unit_price: '50.00', saved_line: 2 }],
}

const handlers = {
  show: vi.fn<(event: H3Event) => unknown>(), preview: vi.fn<(event: H3Event) => unknown>(), correct: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(apiPath, { method: 'GET', handler: event => handlers.show(event) })
registerEndpoint(`${apiPath}/correction/preview`, { method: 'POST', handler: async (event) => {
  previews.push(await readBody(event))
  return handlers.preview(event)
} })
registerEndpoint(`${apiPath}/correction`, { method: 'POST', handler: async (event) => {
  corrections.push({ key: getHeader(event, 'Idempotency-Key'), body: await readBody(event) })
  return handlers.correct(event)
} })
const listOf = (data: unknown[]) => ({ data, meta: { current_page: 1, last_page: 1, total: data.length } })
registerEndpoint(`/api${companyPath}/tax-rates`, { method: 'GET', handler: () => listOf([
  { id: 'rate-8', name: 'Service tax 10%', tax_type_code: '02', percentage: '10.00' }, { id: 'rate-0', name: 'No tax', tax_type_code: '06', percentage: '0.00' },
]) })
registerEndpoint(`/api${companyPath}/customers`, { method: 'GET', handler: () => listOf([{ id: 'customer-2', name: 'Kedai Lain' }]) })
registerEndpoint(`/api${companyPath}/products`, { method: 'GET', handler: () => listOf([
  { id: 'product-2', sku: 'PPR-A4', name: 'A4 paper', unit_code: 'RM', unit_price: '14.5000', default_tax_rate_id: 'rate-0', classification_code: '022' },
]) })

let mounted: VueWrapper | undefined
let previews: Record<string, unknown>[]
let corrections: { key: string | undefined, body: Record<string, unknown> }[]

const button = (page: VueWrapper, text: string) => {
  const match = page.findAll('button').find(item => item.text() === text)
  if (!match) {
    throw new Error(`No button says "${text}".`)
  }
  return match
}
const textOf = (page: VueWrapper, selector: string) => page.get(selector).text().replace(/\s+/g, ' ')
const waitForPreviews = (count: number) => vi.waitFor(async () => {
  expect(previews).toHaveLength(count)
  await flushPromises()
})

async function openPage(shown: unknown = invoice) {
  handlers.show.mockReturnValue({ data: shown })
  // In the document, because focus only works there.
  const page = await mountSuspended(InvoicePage, { route: pagePath, attachTo: document.body })
  mounted = page
  await vi.waitFor(() => expect(page.text()).not.toContain('Loading'))
  await flushPromises()
  return page
}

/** The form asks once at the start which details are different today. */
async function openForm(shown: unknown = invoice) {
  const page = await openPage(shown)
  await button(page, 'Correct invoice').trigger('click')
  await waitForPreviews(1)
  return page
}

async function review(page: VueWrapper) {
  const before = previews.length
  await page.get('form').trigger('submit')
  await waitForPreviews(before + 1)
  await flushPromises()
}

const line = (page: VueWrapper, number: number, label: string) => {
  const group = page.get(`[role="group"][aria-label="Line ${number}"]`)
  const match = group.findAll('label').find(item => item.text() === label)
  return group.get<HTMLInputElement>(`[id="${match?.attributes('for')}"]`)
}
const radio = (page: VueWrapper, legend: string, label: string) => {
  const group = page.findAll('fieldset').find(item => item.get('legend').text() === legend)
  return group!.findAll('label').find(item => item.text().startsWith(label))!.get<HTMLInputElement>('input')
}

beforeEach(() => {
  clearNuxtData()
  previews = []
  corrections = []
  Object.values(handlers).forEach(handler => handler.mockReset())
  handlers.preview.mockReturnValue({ data: preview })
  handlers.correct.mockReturnValue({ data: corrected })
})

afterEach(() => {
  mounted?.unmount()
  mounted = undefined
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

test.each(['invalid', 'rejected'])('an invoice that is %s can be corrected', async (status) => {
  const page = await openPage({ ...invoice, status })

  expect(page.text()).toContain('LHDN refused this invoice, so you can correct it.')
  expect(button(page, 'Correct invoice').exists()).toBe(true)
})

test.each(['queued', 'submitted', 'valid', 'cancelled', 'needs_reconciliation'])('an invoice that is %s cannot be corrected', async (status) => {
  const page = await openPage({ ...invoice, status })

  expect(page.text()).toContain('This invoice is issued, so it can no longer be changed.')
  expect(page.findAll('button').map(item => item.text())).not.toContain('Correct invoice')
})

test('the form is filled with the invoice, has the reasons of LHDN beside it, and gets the focus', async () => {
  const page = await openForm()

  expect(page.get('h2').text()).toBe('Correct this invoice')
  expect(document.activeElement).toBe(page.get('h2').element)
  expect(page.text()).toContain('It keeps its number and its issue date, 20 Dec 2026.')
  expect(textOf(page, 'aside')).toContain('Buyer TIN is wrong (CV317)')
  expect(field(page, 'Customer').element.value).toBe('Kedai Maju')
  expect(field(page, 'Due date').element.value).toBe('2027-01-19')
  expect(line(page, 1, 'Quantity').element.value).toBe('5')
  expect(line(page, 1, 'Tax rate').findAll('option').map(option => option.text()))
    .toEqual(['None', 'Service tax 8% (saved on this invoice)', 'Service tax 10%', 'No tax'])
  expect(previews).toEqual([unchanged])
})

test('the totals use the saved tax, and today’s only when the user picks a rate', async () => {
  const page = await openForm()
  await line(page, 1, 'Quantity').setValue('4')
  expect(textOf(page, 'dl')).toContain('Total payableRM 97.20')

  await line(page, 1, 'Tax rate').setValue('rate-8')
  expect(textOf(page, 'dl')).toContain('Total payableRM 98.00')

  await review(page)
  expect((previews[1]!.lines as unknown[])[0]).toEqual({ ...sentLine, quantity: '4', tax_rate_id: 'rate-8', keeps_saved_tax: false })
})

test('a line that keeps its saved tax still keeps it when the user picks another product', async () => {
  const page = await openForm()
  const product = line(page, 1, 'Product')
  await product.setValue('PPR')
  await vi.waitFor(() => expect(page.findAll('[role="option"]')).toHaveLength(1))
  await page.get('[role="option"]').trigger('click')

  expect(line(page, 1, 'Description').element.value).toBe('A4 paper')
  await review(page)
  expect((previews[1]!.lines as unknown[])[0]).toMatchObject({ product_id: 'product-2', tax_rate_id: null, keeps_saved_tax: true })
})

test('a removed line and a new one are sent as such', async () => {
  const page = await openForm()
  await page.get('[aria-label="Remove line 1"]').trigger('click')
  await button(page, 'Add line').trigger('click')
  await line(page, 2, 'Description').setValue('Transport')
  expect(line(page, 2, 'Tax rate').findAll('option').map(option => option.text())).toEqual(['None', 'Service tax 10%', 'No tax'])

  await review(page)

  expect(previews[1]!.lines).toEqual([
    unchanged.lines[1],
    { ...sentLine, product_id: null, description: 'Transport', classification_code: null, unit_code: null, quantity: '1', unit_price: '0.00', saved_line: null, keeps_saved_tax: false },
  ])
})

test('says which details are different today, and lets the user take them', async () => {
  handlers.preview.mockReturnValue({ data: { ...preview, newer_details: { customer: ['tin', 'id_value'], company: [] } } })
  const page = await openForm()

  const [customer, company] = page.findAll('fieldset').map(item => item.text().replace(/\s+/g, ' '))
  expect(customer).toContain('Different now: TIN, ID number')
  expect(company).toContain('No differences')
  expect(page.findAll('fieldset a').map(item => item.attributes())).toMatchObject([
    { href: `${companyPath}/customers/customer-1`, target: '_blank' }, { href: `${companyPath}/profile`, target: '_blank' },
  ])
  expect(radio(page, 'Customer details', 'Keep').element.checked).toBe(true)

  await radio(page, 'Customer details', 'Use').setValue(true)
  await radio(page, 'Company details', 'Use').setValue(true)
  await review(page)
  expect(previews[1]).toMatchObject({ customer_details: 'current', company_details: 'current' })
})

test('looks for newer details again when the user comes back from another tab', async () => {
  const page = await openForm()
  handlers.preview.mockReturnValue({ data: { ...preview, newer_details: { customer: ['tin'], company: [] } } })

  document.dispatchEvent(new Event('visibilitychange'))
  await waitForPreviews(2)

  expect(page.get('fieldset').text()).toContain('Different now: TIN')
})

test('says so when the details could not be compared', async () => {
  handlers.preview.mockImplementation(failWith(500, {}))
  const page = await openForm()

  await vi.waitFor(() => expect(page.get('fieldset').text()).toContain('The details of today could not be compared.'))
})

test('another customer always brings the details of today', async () => {
  const page = await openForm()
  await field(page, 'Customer').setValue('Lain')
  await vi.waitFor(() => expect(page.findAll('[role="option"]')).toHaveLength(1))
  await page.get('[role="option"]').trigger('click')
  await flushPromises()

  expect(page.get('fieldset').text()).toContain('Another customer always brings the details of today.')
  expect(page.get('fieldset').findAll('input')).toHaveLength(0)
  await review(page)
  expect(previews[1]).toMatchObject({ customer_id: 'customer-2', customer_details: 'current' })
})

test('the review lists every change, the stock, the taxes and the warnings, and never an ID number', async () => {
  const page = await openForm()
  handlers.preview.mockReturnValue({ data: {
    ...preview, total_payable: '86.40', is_reordered: true,
    changes: [
      { field: 'due_date', before: '2027-01-19', after: null }, { field: 'round_to_five_sen', before: false, after: true },
      { field: 'customer.tin', before: 'C4040404041', after: 'C2584563200' }, { field: 'customer.id_value', is_hidden: true },
      { field: 'total_payable', before: '1080.00', after: '86.40' },
    ],
    lines: [
      { type: 'changed', line: 1, saved_line: 2, description: 'Cable', total: '10.00', changes: [
        { field: 'quantity', before: '5.0000', after: '4.0000' }, { field: 'product_sku', before: 'CBL-001', after: null },
      ] },
      { type: 'added', line: 2, saved_line: null, description: 'Transport', total: '20.00', changes: [] },
      { type: 'removed', line: null, saved_line: 3, description: 'Installation', total: '30.00', changes: [] },
    ],
    stock: [{ product_id: 'a', sku: 'PEN', change: '1.0000' }, { product_id: 'b', sku: 'INK', change: '-2.5000' }],
    saved_taxes: [
      { line: 1, saved: { name: 'Service tax 8%', percentage: '8.00', tax_type_code: '02', exemption_reason: null }, today: { name: 'Service tax 10%', percentage: '10.00', tax_type_code: '02', exemption_reason: null } },
      { line: 2, saved: { name: 'Old tax', percentage: '5.00', tax_type_code: '02', exemption_reason: null }, today: null },
    ],
    warnings: [{ field: 'notes', message: 'Notes: “😀”' }],
  } })

  await review(page)

  expect(isOpen(page)).toBe(true)
  expect(page.get('dialog h2').text()).toBe('Correct invoice INV-000012?')
  // On a button at the end, a phone would skip the changes.
  expect(document.activeElement).toBe(page.get('dialog h2').element)
  expect(page.findAll('dialog tbody tr').map(row => row.findAll('th, td').map(cell => cell.text()))).toEqual([
    ['Due date', '19 Jan 2027', '–'], ['Round the total to five sen', 'No', 'Yes'],
    ['Customer: TIN', 'C4040404041', 'C2584563200'], ['Customer: ID number', 'Changed (not shown)'],
    ['Line 1: Quantity', '5', '4'], ['Line 1: Product', 'CBL-001', '–'],
    ['Line 2: Transport', '–', 'New, RM 20.00'], ['Old line 3: Installation', 'RM 30.00', 'Removed'],
    ['Total payable', 'RM 1,080.00', 'RM 86.40'],
  ])
  const text = textOf(page, 'dialog')
  expect(text).toContain('The lines are in another order.')
  expect(text).toContain('PEN: 1 comes back to the stock')
  expect(text).toContain('INK: 2.5 is taken from the stock')
  expect(text).toContain('Line 1 keeps Service tax 8% (8%). Today this rate is Service tax 10% (10%).')
  expect(text).toContain('Line 2 keeps Old tax (5%). This rate no longer exists.')
  expect(text).toContain('Notes: “😀”')
})

test('a review without changes says that the same invoice is sent again', async () => {
  const page = await openForm()
  await review(page)

  expect(page.get('dialog').text()).toContain('Nothing changes. The same invoice is sent to LHDN again.')
  expect(page.find('dialog table').exists()).toBe(false)
})

test('problems are shown in the form, beside their fields, and nothing can be sent', async () => {
  const page = await openForm()
  await line(page, 2, 'Quantity').setValue('9')
  handlers.preview.mockReturnValue({ data: { ...preview, problems: {
    'lines.1.quantity': ['Line 2: There is not enough stock. The current level is 1.'], 'customer.city': ['Add the city of the customer.'],
    'company.phone': ['Add the phone of your company.'], 'connection': ['Connect to MyInvois first.'],
  } } })

  await review(page)

  expect(isOpen(page)).toBe(false)
  expect(line(page, 2, 'Quantity').element.value).toBe('9')
  expect(line(page, 2, 'Quantity').attributes('aria-invalid')).toBe('true')
  expect(document.activeElement).toBe(line(page, 2, 'Quantity').element)
  expect(page.get('[role="alert"]').findAll('li')).toHaveLength(4)
  expect(page.findAll('.problem-links a').map(item => item.attributes('href')))
    .toEqual([`${companyPath}/myinvois`, `${companyPath}/profile`, `${companyPath}/customers/customer-1`])
  expect(corrections).toEqual([])
})

test('input that the server cannot calculate is marked, and the text is kept', async () => {
  const page = await openForm()
  await field(page, 'Due date').setValue('2026-01-01')
  handlers.preview.mockImplementation(failWith(422, { message: 'Wrong', errors: { due_date: ['Too early.'] } }))

  await review(page)

  expect(errorBeside(page, 'Due date')).toBe('Too early.')
  expect(field(page, 'Due date').element.value).toBe('2026-01-01')
  expect(isOpen(page)).toBe(false)
})

test('sends exactly what was reviewed, and shows the invoice on its way', async () => {
  const scroll = vi.spyOn(Element.prototype, 'scrollIntoView')
  const page = await openForm()
  await line(page, 1, 'Quantity').setValue('4')
  await review(page)

  await button(page, 'Correct and send to LHDN').trigger('click')
  await vi.waitFor(() => expect(page.find('form').exists()).toBe(false))

  expect(corrections).toHaveLength(1)
  expect(corrections[0]!.key).toMatch(/^[\w-]{36}$/)
  expect(corrections[0]!.body).toEqual(previews[1])
  expect(page.get('.details').text()).toContain('Queued')
  expect(page.text()).toContain('The invoice is corrected and is being sent to LHDN.')
  expect(page.element.contains(document.activeElement)).toBe(true)
  // The button was at the end of a long form, and the message is at the start.
  expect(scroll).toHaveBeenCalledWith({ block: 'start' })
})

test('a double click sends one correction', async () => {
  let answer: (body: unknown) => void = () => {}
  handlers.correct.mockImplementation(() => new Promise(resolve => answer = resolve))
  const page = await openForm()
  await review(page)

  const send = button(page, 'Correct and send to LHDN')
  await Promise.all([send.trigger('click'), send.trigger('click')])
  await vi.waitFor(() => expect(corrections).toHaveLength(1))
  await forceClose(page)
  expect(isOpen(page)).toBe(true)

  answer({ data: corrected })
  await vi.waitFor(() => expect(page.find('form').exists()).toBe(false))
  expect(corrections).toHaveLength(1)
})

test('trying again after a lost answer uses the same key, and another content gets a new one', async () => {
  handlers.correct.mockImplementation(failWith(500, {}))
  const page = await openForm()
  await review(page)
  for (const count of [1, 2]) {
    await button(page, 'Correct and send to LHDN').trigger('click')
    await vi.waitFor(() => expect(corrections).toHaveLength(count))
    await flushPromises()
  }
  expect(page.get('dialog [role="alert"]').text()).toContain('could not be corrected')
  await button(page, 'Go back').trigger('click')
  await flushPromises()

  // Also after another look at the same content.
  await review(page)
  await button(page, 'Correct and send to LHDN').trigger('click')
  await vi.waitFor(() => expect(corrections).toHaveLength(3))
  await flushPromises()
  await button(page, 'Go back').trigger('click')
  await flushPromises()
  await field(page, 'Notes').setValue('Other')
  await review(page)
  await button(page, 'Correct and send to LHDN').trigger('click')
  await vi.waitFor(() => expect(corrections).toHaveLength(4))

  const keys = corrections.map(({ key }) => key)
  expect(new Set(keys.slice(0, 3)).size).toBe(1)
  expect(keys[3]).not.toBe(keys[0])
})

test('a problem that comes up while sending goes back to the form', async () => {
  const page = await openForm()
  await review(page)
  handlers.correct.mockImplementation(failWith(422, { message: 'Wrong', errors: { 'lines.0.quantity': ['Line 1: There is not enough stock.'] } }))

  await button(page, 'Correct and send to LHDN').trigger('click')
  await vi.waitFor(() => expect(isOpen(page)).toBe(false))
  await flushPromises()

  expect(page.get('[role="alert"]').text()).toContain('Line 1: There is not enough stock.')
  expect(line(page, 1, 'Quantity').attributes('aria-invalid')).toBe('true')
})

test.each(['review', 'send'])('when somebody else was faster at the %s, the user can load the newer invoice', async (moment) => {
  const refuse = failWith(409, { message: 'This invoice was changed somewhere else.', reason: 'stale_version' })
  const page = await openForm()
  await field(page, 'Notes').setValue('My text')
  if (moment === 'review') {
    handlers.preview.mockImplementation(refuse)
    await review(page)
  }
  else {
    handlers.correct.mockImplementation(refuse)
    await review(page)
    await button(page, 'Correct and send to LHDN').trigger('click')
  }
  await vi.waitFor(() => expect(page.get('dialog').text()).toContain('This invoice was changed somewhere else.'))
  expect(field(page, 'Notes').element.value).toBe('My text')

  handlers.show.mockReturnValue({ data: { ...corrected, status: 'valid' } })
  await button(page, 'Load the newer version').trigger('click')
  await vi.waitFor(() => expect(page.find('form').exists()).toBe(false))
  expect(page.get('.details').text()).toContain('Valid')
})

test('going back asks first when something was changed', async () => {
  const confirm = vi.fn(() => false)
  vi.stubGlobal('confirm', confirm)
  const page = await openForm()
  await field(page, 'Notes').setValue('My text')

  await button(page, 'Back without changes').trigger('click')
  expect(confirm).toHaveBeenCalledOnce()
  expect(page.find('form').exists()).toBe(true)

  confirm.mockReturnValue(true)
  await button(page, 'Back without changes').trigger('click')
  expect(page.find('form').exists()).toBe(false)
  expect(page.element.contains(document.activeElement)).toBe(true)
  expect(corrections).toEqual([])
})

test('leaving the page or closing the tab asks first only when something was changed', async () => {
  const confirm = vi.fn(() => false)
  vi.stubGlobal('confirm', confirm)
  const page = await openForm()
  const closing = () => {
    const event = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(event)
    return event.defaultPrevented
  }
  expect(closing()).toBe(false)

  await field(page, 'Notes').setValue('My text')
  expect(closing()).toBe(true)
  await useRouter().push(`${companyPath}/customers`)
  expect(confirm).toHaveBeenCalledOnce()
  expect(useRouter().currentRoute.value.path).toBe(pagePath)
})
