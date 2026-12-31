import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { getHeader, readBody, type H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import CreditNotePage from '~/pages/companies/[company]/credit-notes/[creditNote].vue'
import NewCreditNotePage from '~/pages/companies/[company]/credit-notes/new.vue'
import InvoicePage from '~/pages/companies/[company]/invoices/[invoice].vue'
import { stockReasonLabel } from '~/utils/stockReasons'
import { errorBeside, failWith, field, forceClose, isOpen } from './support'

const companyPath = '/companies/01k00000000000000000company'
const invoiceId = '01k0000000000000000invoice'
const noteId = '01k000000000000000000note'
const invoicePath = `${companyPath}/invoices/${invoiceId}`
const notePath = `${companyPath}/credit-notes/${noteId}`
const NOT_SENT = 'Issued, not sent to LHDN'

const party = {
  name: 'Kedai Maju', tin: 'C2584563200', sst_number: null, phone: '+60123456789', email: null, address_line_1: '12 Jalan Besar',
  address_line_2: null, address_line_3: null, postcode: '50480', city: 'Kuala Lumpur', state: '14', country_code: 'MYS',
}
const cable = {
  product_id: 'product-1', product_sku: 'CBL-001', description: 'Network cable', classification_code: '022', unit_code: 'MTR',
  quantity: '5.0000', unit_price: '10.0000', discount: '0.00', tax_rate_id: 'rate-1', tax_name: 'Service tax', tax_type_code: '02',
  tax_percentage: '8.00', tax_exemption_reason: null, gross: '50.00', taxable: '50.00', tax: '4.00', total: '54.00',
}
const consulting = {
  ...cable, product_id: null, product_sku: null, description: 'Consulting', unit_code: 'HUR', quantity: '2.0000', unit_price: '1000.0000',
  gross: '2000.00', taxable: '2000.00', tax: '160.00', total: '2160.00',
}
const left = [
  { line: 1, quantity: '3.0000', taxable: '30.00', tax: '2.40' },
  { line: 2, quantity: '2.0000', taxable: '2000.00', tax: '160.00' },
]
const listed = { id: noteId, number: 'CN-000001', status: 'not_sent', issue_date: '2026-12-27', total_payable: '21.60' }
const valid = {
  id: invoiceId, number: 'INV-000001', status: 'valid', version: 5, customer_id: 'customer-1', customer_name: 'Kedai Maju',
  issue_date: '2026-12-01', due_date: null, payment_terms: null, notes: null, round_to_five_sen: false,
  seller: party, buyer: party, lines: [cable, consulting], tax_subtotals: [],
  total_excluding_tax: '2050.00', total_tax: '164.00', total_including_tax: '2214.00', rounding: '0.00', total_payable: '2214.00',
  payment_status: 'unpaid', amount_paid: '0.00', amount_credited: '21.60', balance: '2192.40', refund_due: '0.00', payments: [],
  credit_notes: [listed], credit_left: left,
  cancellation: { until: null, is_too_late: false, requested_at: null, cancelled_at: null, reason: null },
}
const note = {
  id: noteId, number: 'CN-000001', status: 'not_sent', version: 1, reason: 'Damaged in transport', issue_date: '2026-12-27',
  invoice: { id: invoiceId, number: 'INV-000001', status: 'valid' }, customer_name: 'Kedai Maju', seller: party, buyer: party,
  lines: [
    { ...cable, original_line: 1, credits: 'quantity', goods_returned: true, quantity: '2.0000', gross: '20.00', taxable: '20.00', tax: '1.60', total: '21.60' },
    { ...consulting, original_line: 2, credits: 'amount', goods_returned: null, quantity: '1.0000', unit_code: 'C62', taxable: '100.00', tax: '8.00', total: '108.00' },
  ],
  tax_subtotals: [], total_excluding_tax: '120.00', total_tax: '9.60', total_including_tax: '129.60', rounding: '0.00', total_payable: '129.60',
  cancelled_at: null as string | null, cancel_reason: null as string | null,
  lhdn: {
    is_connected: true, uuid: null, submitted_at: null, validated_at: null, validation_link: null, errors: [], problem: null, retry_at: null, attention: null,
  },
  cancel_requested_at: null, cancellable_until: null, is_too_late_to_cancel: false,
}
const cancelledNote = { ...note, status: 'cancelled', version: 2, cancelled_at: '2026-12-27T02:00:00.000000Z', cancel_reason: 'Entered by mistake' }
const preview = {
  lines: [{ line: 1, taxable: '20.00', tax: '1.60', total: '21.60' }],
  total_excluding_tax: '20.00', total_tax: '1.60', total_including_tax: '21.60', rounding: '0.00', total_payable: '21.60',
}

const handlers = {
  invoice: vi.fn<(event: H3Event) => unknown>(), preview: vi.fn<(event: H3Event) => unknown>(),
  issue: vi.fn<(event: H3Event) => unknown>(), note: vi.fn<(event: H3Event) => unknown>(), cancel: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(`/api${invoicePath}`, { method: 'GET', handler: event => handlers.invoice(event) })
registerEndpoint(`/api${invoicePath}/credit-notes/preview`, { method: 'POST', handler: event => handlers.preview(event) })
registerEndpoint(`/api${invoicePath}/credit-notes`, { method: 'POST', handler: event => handlers.issue(event) })
registerEndpoint(`/api${notePath}`, { method: 'GET', handler: event => handlers.note(event) })
registerEndpoint(`/api${notePath}/cancel`, { method: 'POST', handler: event => handlers.cancel(event) })
registerEndpoint(`/api${companyPath}/tax-rates`, {
  method: 'GET', handler: () => ({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } }),
})

let mounted: VueWrapper | undefined
// What the server received, in order.
let requests: { key: string | undefined, body: unknown }[]

async function open(component: Parameters<typeof mountSuspended>[0], route: string) {
  // In the document, because focus only works there.
  const page = await mountSuspended(component, { route, attachTo: document.body })
  mounted = page
  await vi.waitFor(() => expect(page.text()).not.toContain('Loading'))
  await flushPromises()
  return page
}
const openForm = () => open(NewCreditNotePage, `${companyPath}/credit-notes/new?invoice=${invoiceId}`)
const openNote = () => open(CreditNotePage, notePath)
const openInvoice = () => open(InvoicePage, invoicePath)

function answer(handler: typeof handlers.issue, reply: (event: H3Event) => unknown) {
  handler.mockImplementation(async (event) => {
    requests.push({ key: getHeader(event, 'Idempotency-Key'), body: await readBody(event) })
    return reply(event)
  })
}

function button(page: VueWrapper, name: string) {
  const match = page.findAll('button').find(item => item.text() === name)
  if (!match) {
    throw new Error(`No button is called "${name}".`)
  }
  return match
}

const textOf = (part: DOMWrapper<Element> | VueWrapper) => part.text().replace(/\s+/g, ' ')
const alertOf = (page: VueWrapper) => textOf(page.get('[role="alert"]'))

/** Both lines have the same labels, so this looks only at one of them. */
function lineField(page: VueWrapper, line: number, label: string) {
  const match = page.findAll('fieldset')[line - 1]?.findAll('label').find(item => item.text() === label)
  if (!match) {
    throw new Error(`Line ${line} has no field "${label}".`)
  }
  return page.get<HTMLInputElement>(`#${match.attributes('for')}`)
}
function lineError(page: VueWrapper, line: number, label: string) {
  const input = lineField(page, line, label)
  return input.attributes('aria-invalid') === 'true' ? page.get(`#${input.attributes('aria-describedby')}`).text() : undefined
}

async function creditQuantity(page: VueWrapper, quantity: string, returned: 'yes' | 'no' | null = 'yes') {
  await lineField(page, 1, 'Credit').setValue('quantity')
  await lineField(page, 1, 'Quantity to credit').setValue(quantity)
  if (returned) {
    await lineField(page, 1, 'Did the goods come back?').setValue(returned)
  }
  await field(page, 'Reason').setValue('Damaged in transport')
}

const submitForm = (page: VueWrapper) => page.get('form').trigger('submit')

async function reviewNote(page: VueWrapper, quantity = '2') {
  await creditQuantity(page, quantity)
  await submitForm(page)
  await vi.waitFor(() => expect(isOpen(page)).toBe(true))
}

beforeEach(() => {
  clearNuxtData()
  requests = []
  handlers.invoice.mockReset().mockReturnValue({ data: valid })
  handlers.preview.mockReset().mockReturnValue({ data: preview })
  handlers.note.mockReset().mockReturnValue({ data: note })
  handlers.issue.mockReset()
  handlers.cancel.mockReset()
  answer(handlers.issue, () => ({ data: note }))
  answer(handlers.cancel, () => ({ data: cancelledNote }))
})

afterEach(() => {
  mounted?.unmount()
  mounted = undefined
})

test('the form shows what can still be credited on each line', async () => {
  const page = await openForm()

  expect(textOf(page.get('h1'))).toBe('New credit note')
  expect(page.findAll('a').some(link => link.attributes('href') === invoicePath)).toBe(true)
  expect(page.findAll('fieldset').map(line => textOf(line.get('p')))).toEqual([
    'Left to credit: 3 MTR, RM 30.00 before tax', 'Left to credit: 2 HUR, RM 2,000.00 before tax',
  ])
})

test('a line without anything left says so and has no fields', async () => {
  handlers.invoice.mockReturnValue({ data: { ...valid, credit_left: [{ line: 1, quantity: '0.0000', taxable: '0.00', tax: '0.00' }, left[1]] } })
  const page = await openForm()

  expect(textOf(page.findAll('fieldset')[0]!)).toContain('This line is fully credited.')
  expect(page.findAll('fieldset')[0]!.find('select').exists()).toBe(false)
})

test('an invoice without anything to credit has no form', async () => {
  handlers.invoice.mockReturnValue({ data: { ...valid, status: 'submitted', credit_left: [] } })
  const page = await openForm()

  expect(page.find('form').exists()).toBe(false)
  expect(page.text()).toContain('This invoice cannot have a credit note now.')
})

test('says at once when a quantity is more than what is left, and asks the server nothing', async () => {
  const page = await openForm()
  await creditQuantity(page, '3.0001')

  expect(lineError(page, 1, 'Quantity to credit')).toBe('At most 3 MTR can still be credited.')
  await submitForm(page)
  await vi.waitFor(() => expect(alertOf(page)).toBe('The credit note was not issued. Check the marked fields.'))
  await vi.waitFor(() => expect(document.activeElement).toBe(lineField(page, 1, 'Quantity to credit').element))
  expect(handlers.preview).not.toHaveBeenCalled()

  await lineField(page, 1, 'Quantity to credit').setValue('3')
  expect(lineError(page, 1, 'Quantity to credit')).toBeUndefined()
  expect(page.find('[role="alert"]').exists()).toBe(false)
})

test('says at once when an amount is more than what is left', async () => {
  const page = await openForm()
  await lineField(page, 2, 'Credit').setValue('amount')
  await lineField(page, 2, 'Amount before tax (RM)').setValue('2000.01')

  expect(lineError(page, 2, 'Amount before tax (RM)')).toBe('At most RM 2,000.00 before tax can still be credited.')
})

test('asks about the goods only when a quantity of a product is credited', async () => {
  const page = await openForm()
  await creditQuantity(page, '2', null)
  await submitForm(page)
  await vi.waitFor(() => expect(lineError(page, 1, 'Did the goods come back?')).toBe('Say whether the goods came back.'))
  expect(handlers.preview).not.toHaveBeenCalled()

  await lineField(page, 1, 'Credit').setValue('amount')
  expect(() => lineField(page, 1, 'Did the goods come back?')).toThrow()
  await lineField(page, 2, 'Credit').setValue('quantity')
  expect(() => lineField(page, 2, 'Did the goods come back?')).toThrow()
})

test('needs at least one line', async () => {
  const page = await openForm()
  await field(page, 'Reason').setValue('Damaged')
  await submitForm(page)

  await vi.waitFor(() => expect(alertOf(page)).toBe('Choose at least one line to credit.'))
  expect(handlers.preview).not.toHaveBeenCalled()
})

test('shows the whole note and asks before it is issued', async () => {
  const page = await openForm()
  await reviewNote(page)

  const text = textOf(page.get('dialog'))
  expect(text).toContain('Issue this credit note?')
  expect(text).toContain('INV-000001')
  expect(text).toContain('Network cable')
  expect(text).toContain('2 MTR, goods came back')
  expect(text).toContain('Total creditedRM 21.60')
  expect(text).toContain('Damaged in transport')
  expect(handlers.issue).not.toHaveBeenCalled()

  await button(page, 'Back to the form').trigger('click')
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
  expect(handlers.issue).not.toHaveBeenCalled()
  expect(lineField(page, 1, 'Quantity to credit').element.value).toBe('2')
})

test('issues the note and opens it', async () => {
  const page = await openForm()
  await lineField(page, 2, 'Credit').setValue('amount')
  await lineField(page, 2, 'Amount before tax (RM)').setValue('100')
  await reviewNote(page)
  await page.get('dialog form').trigger('submit')

  await vi.waitFor(() => expect(useRoute().path).toBe(notePath))
  expect(requests).toEqual([{
    key: expect.stringMatching(/^[0-9a-f-]{36}$/),
    body: { reason: 'Damaged in transport', lines: [{ line: 1, quantity: '2', goods_returned: true }, { line: 2, amount: '100' }] },
  }])
})

test('a service never says that goods came back', async () => {
  const page = await openForm()
  await lineField(page, 2, 'Credit').setValue('quantity')
  await lineField(page, 2, 'Quantity to credit').setValue('1')
  await field(page, 'Reason').setValue('Too many hours')
  await submitForm(page)
  await vi.waitFor(() => expect(isOpen(page)).toBe(true))
  await page.get('dialog form').trigger('submit')

  await vi.waitFor(() => expect(requests).toHaveLength(1))
  expect(requests[0]?.body).toMatchObject({ lines: [{ line: 2, quantity: '1', goods_returned: false }] })
})

test('a double click issues one note', async () => {
  let finish: (body: unknown) => void = () => {}
  answer(handlers.issue, () => new Promise((resolve) => {
    finish = resolve
  }))
  const page = await openForm()
  await reviewNote(page)

  const form = page.get('dialog form').element
  form.dispatchEvent(new Event('submit', { cancelable: true }))
  form.dispatchEvent(new Event('submit', { cancelable: true }))
  await vi.waitFor(() => expect(requests).toHaveLength(1))
  await flushPromises()
  // Closing the dialog meanwhile must not open the form for a second note.
  await forceClose(page)

  expect(isOpen(page)).toBe(true)
  expect(requests).toHaveLength(1)
  finish({ data: note })
  await vi.waitFor(() => expect(useRoute().path).toBe(notePath))
  expect(requests).toHaveLength(1)
})

test('trying again after a lost answer sends the same key, also after going back to the form', async () => {
  answer(handlers.issue, failWith(500, { message: 'Server Error' }))
  const page = await openForm()
  await reviewNote(page)
  await page.get('dialog form').trigger('submit')
  await vi.waitFor(() => expect(textOf(page.get('dialog [role="alert"]'))).toBe('The credit note could not be issued. Try again.'))
  await button(page, 'Back to the form').trigger('click')
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))

  await submitForm(page)
  await vi.waitFor(() => expect(isOpen(page)).toBe(true))
  await page.get('dialog form').trigger('submit')
  await vi.waitFor(() => expect(requests).toHaveLength(2))

  expect(requests[1]?.key).toBe(requests[0]?.key)
})

test('when someone else credited the line meanwhile, the form shows the new limit and keeps the input', async () => {
  answer(handlers.issue, failWith(422, { message: 'Invalid.', errors: { 'lines.0.quantity': ['Line 1: at most 1 can still be credited.'] } }))
  const page = await openForm()
  await reviewNote(page)
  handlers.invoice.mockReturnValue({ data: { ...valid, credit_left: [{ line: 1, quantity: '1.0000', taxable: '10.00', tax: '0.80' }, left[1]] } })
  await page.get('dialog form').trigger('submit')

  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
  await vi.waitFor(() => expect(lineError(page, 1, 'Quantity to credit')).toBe('At most 1 MTR can still be credited.'))
  expect(textOf(page.findAll('fieldset')[0]!.get('p'))).toBe('Left to credit: 1 MTR, RM 10.00 before tax')
  expect(lineField(page, 1, 'Quantity to credit').element.value).toBe('2')
})

test('shows why the server refuses a note', async () => {
  handlers.preview.mockImplementation(failWith(409, { message: 'Only an invoice that LHDN found valid can have a credit note.', reason: 'not_valid' }))
  const page = await openForm()
  await creditQuantity(page, '2')
  await submitForm(page)

  await vi.waitFor(() => expect(alertOf(page)).toBe('Only an invoice that LHDN found valid can have a credit note.'))
  expect(page.find('dialog').exists()).toBe(false)
})

test('the invoice lists its credit notes and links to a new one', async () => {
  const cancelled = { ...listed, id: 'other', number: 'CN-000002', status: 'cancelled' }
  handlers.invoice.mockReturnValue({ data: { ...valid, credit_notes: [listed, cancelled] } })
  const page = await openInvoice()

  const section = page.get('section[aria-labelledby="credit-notes-heading"]')
  expect(section.findAll('tbody tr').map(row => row.findAll('th, td').map(textOf))).toEqual([
    ['CN-000001', NOT_SENT, '27 Dec 2026', '21.60'], ['CN-000002', 'Cancelled', '27 Dec 2026', '21.60'],
  ])
  expect(section.findAll('a').map(link => link.attributes('href'))).toEqual([
    `${companyPath}/credit-notes/new?invoice=${invoiceId}`, notePath, `${companyPath}/credit-notes/other`,
  ])
})

test.each([
  ['nothing is left', { credit_left: left.map(item => ({ ...item, quantity: '0.0000', taxable: '0.00', tax: '0.00' })) }, true],
  ['the invoice is not valid', { status: 'submitted', credit_left: [], credit_notes: [] }, false],
])('offers no new credit note when %s', async (_, changes, showsSection) => {
  handlers.invoice.mockReturnValue({ data: { ...valid, ...changes } })
  const page = await openInvoice()

  expect(page.find('section[aria-labelledby="credit-notes-heading"]').exists()).toBe(showsSection)
  expect(page.findAll('a').some(link => link.attributes('href')?.includes('credit-notes/new'))).toBe(false)
})

test.each([
  ['refund_due', { amount_paid: '2214.00', balance: '0.00', refund_due: '21.60' }, 'Refund due', 'RM 21.60'],
  ['credited', { amount_credited: '2214.00', balance: '0.00' }, 'Credited', 'RM 2,214.00'],
])('the invoice shows the payment status %s, and takes no payment', async (status, changes, label, amount) => {
  handlers.invoice.mockReturnValue({ data: { ...valid, ...changes, payment_status: status } })
  const page = await openInvoice()

  const rows = page.findAll('section[aria-labelledby="payments-heading"] dl > div').map(row => [textOf(row.get('dt')), textOf(row.get('dd'))])
  expect(rows).toContainEqual(['Payment status', label])
  expect(rows).toContainEqual([label === 'Credited' ? 'Amount credited' : 'Refund due', amount])
  expect(page.findAll('button').some(item => item.text() === 'Record payment')).toBe(false)
})

test('an invoice with an active credit note cannot be cancelled, and says which one comes first', async () => {
  const page = await openInvoice()

  const section = page.get('section[aria-labelledby="cancellation-heading"]')
  expect(textOf(section)).toContain('This invoice has a credit note. Cancel CN-000001 first, and then you can cancel the invoice.')
  expect(section.find('button').exists()).toBe(false)
})

test('the note shows its status, lines, reason and invoice', async () => {
  const page = await openNote()

  expect(textOf(page.get('h1'))).toBe('Credit note CN-000001')
  expect(page.text()).toContain(NOT_SENT)
  expect(page.text()).toContain('Damaged in transport')
  expect(page.findAll('a').find(link => link.text() === 'INV-000001')?.attributes('href')).toBe(invoicePath)
  expect(page.findAll('tbody tr').map(row => row.findAll('th, td').map(textOf))).toEqual([
    ['1', 'Network cable', '2 MTR', 'Yes', '20.00', 'Service tax', '1.60', '21.60'],
    ['2', 'Consulting', 'Amount only', '–', '100.00', 'Service tax', '8.00', '108.00'],
  ])
  expect(textOf(page.findAll('dl > div').find(row => row.text().startsWith('Total credited'))!)).toBe('Total creditedRM 129.60')
  expect(page.text()).not.toContain('Total payable')
})

test('cancelling a note asks first and needs a reason', async () => {
  const page = await openNote()
  await button(page, 'Cancel credit note').trigger('click')
  await vi.waitFor(() => expect(isOpen(page)).toBe(true))
  expect(textOf(page.get('dialog'))).toContain('Cancel credit note CN-000001?')
  expect(field(page, 'Reason').attributes('required')).toBeDefined()
  expect(requests).toEqual([])

  await button(page, 'Keep credit note').trigger('click')
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
  expect(requests).toEqual([])
})

test.each([
  ['valid', true],
  ['cancelled', false],
])('says what happens to the stock when the invoice is %s', async (status, takesStock) => {
  handlers.note.mockReturnValue({ data: { ...note, invoice: { ...note.invoice, status } } })
  const page = await openNote()
  await button(page, 'Cancel credit note').trigger('click')

  expect(textOf(page.get('dialog')).includes('Goods that it added to the stock are taken out again.')).toBe(takesStock)
})

test('a double click cancels a note once, and the page shows it', async () => {
  let finish: (body: unknown) => void = () => {}
  answer(handlers.cancel, () => new Promise((resolve) => {
    finish = resolve
  }))
  const page = await openNote()
  await button(page, 'Cancel credit note').trigger('click')
  await field(page, 'Reason').setValue('Entered by mistake')
  const form = page.get('dialog form').element
  form.dispatchEvent(new Event('submit', { cancelable: true }))
  form.dispatchEvent(new Event('submit', { cancelable: true }))
  await vi.waitFor(() => expect(requests).toHaveLength(1))
  await flushPromises()
  expect(requests).toEqual([{ key: undefined, body: { reason: 'Entered by mistake' } }])

  finish({ data: cancelledNote })
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
  expect(page.text()).toContain('Cancelled')
  expect(page.text()).not.toContain(NOT_SENT)
  expect(page.text()).toContain('Entered by mistake')
  expect(page.findAll('button').some(item => item.text() === 'Cancel credit note')).toBe(false)
  await vi.waitFor(() => expect(document.activeElement?.id).toBe('note-cancellation-heading'))
})

test('says why a note cannot be cancelled, and changes nothing', async () => {
  const message = 'This credit note cannot be cancelled, because its returned goods are no longer in stock.'
  answer(handlers.cancel, failWith(409, { message, reason: 'not_enough_stock' }))
  const page = await openNote()
  await button(page, 'Cancel credit note').trigger('click')
  await field(page, 'Reason').setValue('Entered by mistake')
  await page.get('dialog form').trigger('submit')

  await vi.waitFor(() => expect(textOf(page.get('dialog [role="alert"]'))).toBe(message))
  expect(page.text()).toContain(NOT_SENT)
})

test('a reason that the server refuses is marked', async () => {
  answer(handlers.cancel, failWith(422, { message: 'Invalid.', errors: { reason: ['The reason is too long.'] } }))
  const page = await openNote()
  await button(page, 'Cancel credit note').trigger('click')
  await field(page, 'Reason').setValue('x')
  await page.get('dialog form').trigger('submit')

  await vi.waitFor(() => expect(errorBeside(page, 'Reason')).toBe('The reason is too long.'))
})

test('a note that does not exist says so', async () => {
  handlers.note.mockImplementation(failWith(404, { message: 'Not found.' }))
  const page = await openNote()

  expect(page.text()).toContain('Credit note not found.')
})

test('the stock history names what credit notes did', () => {
  expect(stockReasonLabel('goods_returned')).toBe('Goods returned')
  expect(stockReasonLabel('return_cancelled')).toBe('Goods return cancelled')
})
