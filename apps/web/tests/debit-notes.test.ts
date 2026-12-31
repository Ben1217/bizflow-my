import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { getHeader, readBody, type H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import DebitNotePage from '~/pages/companies/[company]/debit-notes/[debitNote].vue'
import NewDebitNotePage from '~/pages/companies/[company]/debit-notes/new.vue'
import InvoicePage from '~/pages/companies/[company]/invoices/[invoice].vue'
import { errorBeside, failWith, field, forceClose, isOpen } from './support'

const companyPath = '/companies/01k00000000000000000company'
const invoiceId = '01k0000000000000000invoice'
const noteId = '01k000000000000000000note'
const invoicePath = `${companyPath}/invoices/${invoiceId}`
const notePath = `${companyPath}/debit-notes/${noteId}`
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
const consulting = { ...cable, product_id: null, product_sku: null, description: 'Consulting', unit_code: 'HUR', quantity: '2.0000' }
const listed = { id: noteId, number: 'DN-000001', status: 'not_sent', issue_date: '2026-12-27', total_payable: '10.80' }
const valid = {
  id: invoiceId, number: 'INV-000001', status: 'valid', version: 5, customer_id: 'customer-1', customer_name: 'Kedai Maju',
  issue_date: '2026-12-01', due_date: null, payment_terms: null, notes: null, round_to_five_sen: false,
  seller: party, buyer: party, lines: [cable, consulting], tax_subtotals: [],
  total_excluding_tax: '100.00', total_tax: '8.00', total_including_tax: '108.00', rounding: '0.00', total_payable: '108.00',
  payment_status: 'unpaid', amount_paid: '0.00', amount_credited: '0.00', amount_debited: '10.80', balance: '118.80', refund_due: '0.00', payments: [],
  credit_notes: [], debit_notes: [listed], credit_left: [{ line: 1, quantity: '5.0000', taxable: '60.00', tax: '4.80' }],
  cancellation: { until: null, is_too_late: false, requested_at: null as string | null, cancelled_at: null, reason: null },
}
const note = {
  id: noteId, number: 'DN-000001', status: 'not_sent', version: 1, reason: 'Price was too low', issue_date: '2026-12-27',
  invoice: { id: invoiceId, number: 'INV-000001', status: 'valid' }, customer_name: 'Kedai Maju', seller: party, buyer: party,
  lines: [{ ...cable, original_line: 1, quantity: '1.0000', unit_code: 'C62', unit_price: '10.0000', gross: '10.00', taxable: '10.00', tax: '0.80', total: '10.80' }],
  tax_subtotals: [], total_excluding_tax: '10.00', total_tax: '0.80', total_including_tax: '10.80', rounding: '0.00', total_payable: '10.80',
  cancelled_at: null as string | null, cancel_reason: null as string | null,
  lhdn: {
    is_connected: true, uuid: null, submitted_at: null, validated_at: null, validation_link: null, errors: [], problem: null, retry_at: null, attention: null,
  },
  cancel_requested_at: null, cancellable_until: null, is_too_late_to_cancel: false,
}
const cancelledNote = { ...note, status: 'cancelled', version: 2, cancelled_at: '2026-12-27T02:00:00.000000Z', cancel_reason: 'Entered by mistake' }
const preview = {
  lines: [{ line: 1, taxable: '10.00', tax: '0.80', total: '10.80' }],
  total_excluding_tax: '10.00', total_tax: '0.80', total_including_tax: '10.80', rounding: '0.00', total_payable: '10.80',
}

const handlers = {
  invoice: vi.fn<(event: H3Event) => unknown>(), preview: vi.fn<(event: H3Event) => unknown>(),
  issue: vi.fn<(event: H3Event) => unknown>(), note: vi.fn<(event: H3Event) => unknown>(), cancel: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(`/api${invoicePath}`, { method: 'GET', handler: event => handlers.invoice(event) })
registerEndpoint(`/api${invoicePath}/debit-notes/preview`, { method: 'POST', handler: event => handlers.preview(event) })
registerEndpoint(`/api${invoicePath}/debit-notes`, { method: 'POST', handler: event => handlers.issue(event) })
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
const openForm = () => open(NewDebitNotePage, `${companyPath}/debit-notes/new?invoice=${invoiceId}`)
const openNote = () => open(DebitNotePage, notePath)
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

const lineLabel = (line: number) => `${line}. ${[cable, consulting][line - 1]!.description}: amount to add before tax (RM)`

async function fillIn(page: VueWrapper, amount = '10') {
  await field(page, lineLabel(1)).setValue(amount)
  await field(page, 'Reason').setValue('Price was too low')
}
const submitForm = (page: VueWrapper) => page.get('form').trigger('submit')

async function reviewNote(page: VueWrapper) {
  await fillIn(page)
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

test('the form has one amount for each line of the invoice', async () => {
  const page = await openForm()

  expect(textOf(page.get('h1'))).toBe('New debit note')
  expect(page.findAll('a').some(link => link.attributes('href') === invoicePath)).toBe(true)
  expect(field(page, lineLabel(1)).element.value).toBe('')
  expect(field(page, lineLabel(2)).element.value).toBe('')
  expect(page.text()).toContain('The stock does not change.')
})

test.each([
  ['is not valid', { status: 'submitted' }],
  ['may be cancelled at LHDN', { cancellation: { ...valid.cancellation, requested_at: '2026-12-27T02:00:00Z' } }],
])('an invoice that %s has no form', async (_, changes) => {
  handlers.invoice.mockReturnValue({ data: { ...valid, ...changes } })
  const page = await openForm()

  expect(page.find('form').exists()).toBe(false)
  expect(page.text()).toContain('This invoice cannot have a debit note now.')
})

test('needs at least one amount', async () => {
  const page = await openForm()
  await field(page, 'Reason').setValue('Price')
  await submitForm(page)

  await vi.waitFor(() => expect(alertOf(page)).toBe('Enter an amount for at least one line.'))
  expect(handlers.preview).not.toHaveBeenCalled()
})

test('shows the whole note and asks before it is issued', async () => {
  const page = await openForm()
  await reviewNote(page)

  const text = textOf(page.get('dialog'))
  expect(text).toContain('Issue this debit note?')
  expect(text).toContain('INV-000001')
  expect(text).toContain('1. Network cable')
  expect(text).toContain('Total debitedRM 10.80')
  expect(text).toContain('Price was too low')
  expect(text).toContain('The app sends it to LHDN')
  expect(text).not.toContain('stock again')
  expect(handlers.issue).not.toHaveBeenCalled()

  await button(page, 'Back to the form').trigger('click')
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
  expect(field(page, lineLabel(1)).element.value).toBe('10')
})

test('issues only the lines with an amount, and opens the note', async () => {
  const page = await openForm()
  await reviewNote(page)
  await page.get('dialog form').trigger('submit')

  await vi.waitFor(() => expect(useRoute().path).toBe(notePath))
  expect(requests).toEqual([{
    key: expect.stringMatching(/^[0-9a-f-]{36}$/), body: { reason: 'Price was too low', lines: [{ line: 1, amount: '10' }] },
  }])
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
  finish({ data: note })
  await vi.waitFor(() => expect(useRoute().path).toBe(notePath))
  expect(requests).toHaveLength(1)
})

test('trying again after a lost answer sends the same key', async () => {
  answer(handlers.issue, failWith(500, { message: 'Server Error' }))
  const page = await openForm()
  await reviewNote(page)
  await page.get('dialog form').trigger('submit')
  await vi.waitFor(() => expect(textOf(page.get('dialog [role="alert"]'))).toBe('The debit note could not be issued. Try again.'))
  await page.get('dialog form').trigger('submit')
  await vi.waitFor(() => expect(requests).toHaveLength(2))

  expect(requests[1]?.key).toBe(requests[0]?.key)
})

test('an amount that the server refuses is marked on its own line', async () => {
  // The first line has no amount, so the second one is the first of the request.
  handlers.preview.mockImplementation(failWith(422, { message: 'Invalid.', errors: { 'lines.0.amount': ['The amount must be more than zero.'] } }))
  const page = await openForm()
  await field(page, lineLabel(2)).setValue('0')
  await field(page, 'Reason').setValue('Price')
  await submitForm(page)

  await vi.waitFor(() => expect(errorBeside(page, lineLabel(2))).toBe('The amount must be more than zero.'))
  expect(field(page, lineLabel(1)).attributes('aria-invalid')).not.toBe('true')
  await vi.waitFor(() => expect(document.activeElement).toBe(field(page, lineLabel(2)).element))
})

test('the invoice lists its debit notes, links to a new one, and shows what they add', async () => {
  const page = await openInvoice()

  const section = page.get('section[aria-labelledby="debit-notes-heading"]')
  expect(section.findAll('tbody tr').map(row => row.findAll('th, td').map(textOf))).toEqual([['DN-000001', NOT_SENT, '27 Dec 2026', '10.80']])
  expect(section.findAll('a').map(link => link.attributes('href'))).toEqual([`${companyPath}/debit-notes/new?invoice=${invoiceId}`, notePath])
  const rows = page.findAll('section[aria-labelledby="payments-heading"] dl > div').map(row => [textOf(row.get('dt')), textOf(row.get('dd'))])
  expect(rows).toContainEqual(['Amount debited', 'RM 10.80'])
  expect(rows).toContainEqual(['Balance', 'RM 118.80'])
})

test('an invoice that is not valid offers no debit note', async () => {
  handlers.invoice.mockReturnValue({ data: { ...valid, status: 'submitted', debit_notes: [], amount_debited: '0.00' } })
  const page = await openInvoice()

  expect(page.find('section[aria-labelledby="debit-notes-heading"]').exists()).toBe(false)
  expect(page.text()).not.toContain('Amount debited')
})

test('a fully credited invoice can still have a debit note', async () => {
  handlers.invoice.mockReturnValue({ data: { ...valid, credit_left: [{ line: 1, quantity: '0.0000', taxable: '0.00', tax: '0.00' }] } })
  const page = await openInvoice()

  expect(page.findAll('a').some(link => link.attributes('href')?.includes('debit-notes/new'))).toBe(true)
  expect(page.findAll('a').some(link => link.attributes('href')?.includes('credit-notes/new'))).toBe(false)
})

test('a refund that is due does not blame a credit note', async () => {
  handlers.invoice.mockReturnValue({ data: { ...valid, payment_status: 'refund_due', balance: '0.00', refund_due: '5.00' } })
  const page = await openInvoice()

  expect(textOf(page.get('section[aria-labelledby="payments-heading"]'))).toContain('The customer paid more than is owed now.')
})

test.each([
  [[], 'This invoice has a debit note. Cancel DN-000001 first'],
  [[{ ...listed, id: 'credit', number: 'CN-000001' }], 'This invoice has credit and debit notes. Cancel CN-000001, DN-000001 first'],
])('an invoice with active notes cannot be cancelled, and names them', async (credits, message) => {
  handlers.invoice.mockReturnValue({ data: { ...valid, credit_notes: credits } })
  const page = await openInvoice()

  const section = page.get('section[aria-labelledby="cancellation-heading"]')
  expect(textOf(section)).toContain(message)
  expect(section.find('button').exists()).toBe(false)
})

test('the note shows its status, lines, reason and invoice, and nothing about goods', async () => {
  const page = await openNote()

  expect(textOf(page.get('h1'))).toBe('Debit note DN-000001')
  expect(page.text()).toContain(NOT_SENT)
  expect(page.text()).toContain('Price was too low')
  expect(page.findAll('a').find(link => link.text() === 'INV-000001')?.attributes('href')).toBe(invoicePath)
  expect(page.findAll('tbody tr').map(row => row.findAll('th, td').map(textOf))).toEqual([['1', 'Network cable', '10.00', 'Service tax', '0.80', '10.80']])
  expect(textOf(page.findAll('dl > div').find(row => row.text().startsWith('Total debited'))!)).toBe('Total debitedRM 10.80')
  expect(page.text()).not.toMatch(/goods|credited/i)
})

test('a double click cancels a note once, and the page shows it', async () => {
  let finish: (body: unknown) => void = () => {}
  answer(handlers.cancel, () => new Promise((resolve) => {
    finish = resolve
  }))
  const page = await openNote()
  await button(page, 'Cancel debit note').trigger('click')
  expect(textOf(page.get('dialog'))).toContain('Cancel debit note DN-000001?')
  expect(textOf(page.get('dialog'))).not.toContain('Goods')
  await field(page, 'Reason').setValue('Entered by mistake')
  const form = page.get('dialog form').element
  form.dispatchEvent(new Event('submit', { cancelable: true }))
  form.dispatchEvent(new Event('submit', { cancelable: true }))
  await vi.waitFor(() => expect(requests).toHaveLength(1))
  await flushPromises()
  expect(requests).toEqual([{ key: undefined, body: { reason: 'Entered by mistake' } }])

  finish({ data: cancelledNote })
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
  expect(page.text()).toContain('The debit note was cancelled.')
  expect(page.text()).not.toContain(NOT_SENT)
  expect(page.findAll('button').some(item => item.text() === 'Cancel debit note')).toBe(false)
  await vi.waitFor(() => expect(document.activeElement?.id).toBe('note-cancellation-heading'))
})

test('says why a note cannot be cancelled, and changes nothing', async () => {
  const message = 'This debit note cannot be cancelled, because more was credited than the invoice would then allow.'
  answer(handlers.cancel, failWith(409, { message, reason: 'already_credited' }))
  const page = await openNote()
  await button(page, 'Cancel debit note').trigger('click')
  await field(page, 'Reason').setValue('Entered by mistake')
  await page.get('dialog form').trigger('submit')

  await vi.waitFor(() => expect(textOf(page.get('dialog [role="alert"]'))).toBe(message))
  expect(page.text()).toContain(NOT_SENT)
})

test('a note that does not exist says so', async () => {
  handlers.note.mockImplementation(failWith(404, { message: 'Not found.' }))
  const page = await openNote()

  expect(page.text()).toContain('Debit note not found.')
})
