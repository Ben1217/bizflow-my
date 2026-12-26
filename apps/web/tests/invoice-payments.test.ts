import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { getHeader, readBody, type H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import InvoicePage from '~/pages/companies/[company]/invoices/[invoice].vue'
import { errorBeside, failWith, field } from './support'

const companyPath = '/companies/01k00000000000000000company'
const invoiceId = '01k0000000000000000invoice'
const pagePath = `${companyPath}/invoices/${invoiceId}`
const apiPath = `/api${pagePath}`

const party = {
  name: 'Kedai Maju', tin: 'C2584563200', sst_number: null, phone: '+60123456789', email: null, address_line_1: '12 Jalan Besar',
  address_line_2: null, address_line_3: null, postcode: '50480', city: 'Kuala Lumpur', state: '14', country_code: 'MYS',
}
const unpaid = {
  id: invoiceId, number: 'INV-000001', status: 'queued', version: 5, customer_id: 'customer-1', customer_name: 'Kedai Maju',
  issue_date: '2026-12-01', due_date: null, payment_terms: null, notes: null, round_to_five_sen: false,
  seller: party, buyer: party, lines: [], tax_subtotals: [],
  total_excluding_tax: '1000.00', total_tax: '80.00', total_including_tax: '1080.00', rounding: '0.00', total_payable: '1080.00',
  payment_status: 'unpaid', amount_paid: '0.00', balance: '1080.00', payments: [] as unknown[],
}
const first = { id: 'payment-1', amount: '1000.00', paid_on: '2026-12-05', method: '03', reference: 'TRX-1', voided_at: null }
const partial = { ...unpaid, payment_status: 'partial', amount_paid: '1000.00', balance: '80.00', payments: [first] }
const paid = {
  ...unpaid, payment_status: 'paid', amount_paid: '1080.00', balance: '0.00',
  payments: [first, { id: 'payment-2', amount: '80.00', paid_on: '2026-12-06', method: '01', reference: null, voided_at: null }],
}
const voided = { ...unpaid, payments: [{ ...first, voided_at: '2026-12-07T01:00:00.000000Z' }] }

const handlers = {
  show: vi.fn<(event: H3Event) => unknown>(),
  record: vi.fn<(event: H3Event) => unknown>(),
  void: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(apiPath, { method: 'GET', handler: event => handlers.show(event) })
registerEndpoint(`${apiPath}/payments`, { method: 'POST', handler: event => handlers.record(event) })
registerEndpoint(`${apiPath}/payments/payment-1/void`, { method: 'POST', handler: event => handlers.void(event) })
registerEndpoint(`/api${companyPath}/tax-rates`, {
  method: 'GET', handler: () => ({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } }),
})

let mounted: VueWrapper | undefined
// What the server received, in order.
let requests: { key: string | undefined, body: unknown }[]

async function openPage(invoice: unknown) {
  handlers.show.mockReturnValue({ data: invoice })
  // In the document, because focus only works there.
  const page = await mountSuspended(InvoicePage, { route: pagePath, attachTo: document.body })
  mounted = page
  await vi.waitFor(() => expect(page.text()).not.toContain('Loading'))
  await flushPromises()
  return page
}

function button(page: VueWrapper, name: string) {
  const match = page.findAll('button').find(item => (item.attributes('aria-label') ?? item.text()) === name)
  if (!match) {
    throw new Error(`No button is called "${name}".`)
  }
  return match
}

const hasButton = (page: VueWrapper, name: string) =>
  page.findAll('button').some(item => (item.attributes('aria-label') ?? item.text()) === name)

function payments(page: VueWrapper) {
  return page.get('section[aria-labelledby="payments-heading"]')
}

async function openDialog(page: VueWrapper, name: string) {
  await button(page, name).trigger('click')
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(true))
}

const closed = (page: VueWrapper) => vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))

/** What a browser does when Esc is pressed twice: the second time it does not ask, so "cancel" cannot stop it. */
async function forceClose(page: VueWrapper) {
  page.get<HTMLDialogElement>('dialog').element.close()
  await flushPromises()
}

const isOpen = (page: VueWrapper) => page.find<HTMLDialogElement>('dialog').exists() && page.get<HTMLDialogElement>('dialog').element.open

/** Records each request, and then answers it. */
function answerRecord(answer: (event: H3Event) => unknown) {
  handlers.record.mockImplementation(async (event) => {
    requests.push({ key: getHeader(event, 'Idempotency-Key'), body: await readBody(event) })
    return answer(event)
  })
}

beforeEach(() => {
  clearNuxtData()
  // 02:00 on the 27th in Malaysia, while it is still the 26th in UTC.
  vi.useFakeTimers({ now: new Date('2026-12-26T18:00:00Z'), toFake: ['Date'] })
  requests = []
  handlers.show.mockReset()
  handlers.record.mockReset()
  handlers.void.mockReset().mockReturnValue({ data: voided })
  answerRecord(() => ({ data: partial }))
})

afterEach(() => {
  mounted?.unmount()
  mounted = undefined
  vi.useRealTimers()
})

test('an issued invoice links to its PDF', async () => {
  const page = await openPage(unpaid)

  const link = page.findAll('a').find(item => item.text() === 'Download PDF')
  expect(link?.attributes('href')).toBe(`${apiPath}/pdf`)
})

test('shows what is paid, what is left and every payment', async () => {
  const page = await openPage({ ...partial, payments: [{ ...first, id: 'old', voided_at: '2026-12-07T01:00:00.000000Z' }, first] })

  const text = payments(page).text()
  expect(text).toContain('Partially paid')
  expect(text).toContain('RM 1,000.00')
  expect(text).toContain('RM 80.00')
  const rows = payments(page).findAll('tbody tr').map(row => row.findAll('th, td').slice(0, 5).map(cell => cell.text()))
  expect(rows).toEqual([
    ['5 Dec 2026', '1,000.00', 'Bank transfer', 'TRX-1', 'Voided'],
    ['5 Dec 2026', '1,000.00', 'Bank transfer', 'TRX-1', 'Counted'],
  ])
  // A voided payment cannot be voided again.
  expect(payments(page).findAll('tbody button')).toHaveLength(1)
})

test('without payments it says so, and without anything left to pay none can be recorded', async () => {
  const page = await openPage(unpaid)
  expect(payments(page).text()).toContain('Unpaid')
  expect(payments(page).text()).toContain('No payments are recorded yet.')
  mounted?.unmount()
  clearNuxtData()

  const paidPage = await openPage(paid)
  expect(payments(paidPage).text()).toContain('Paid')
  expect(hasButton(paidPage, 'Record payment')).toBe(false)
})

test('the form starts with the whole balance and today in Malaysia', async () => {
  const page = await openPage(partial)
  await openDialog(page, 'Record payment')

  expect(page.get('dialog').text()).toContain('RM 80.00')
  expect(field(page, 'Amount (RM)').element.value).toBe('80.00')
  expect(field(page, 'Payment date').element.value).toBe('2026-12-27')
  expect(field(page, 'Payment method').element.value).toBe('Choose one')
})

test('records a payment and shows the new balance', async () => {
  const page = await openPage(unpaid)
  await openDialog(page, 'Record payment')
  await field(page, 'Amount (RM)').setValue('1000')
  await field(page, 'Payment date').setValue('2026-12-05')
  await field(page, 'Payment method').setValue('03')
  await field(page, 'Reference').setValue('TRX-1')

  await page.get('dialog form').trigger('submit')

  await closed(page)
  expect(requests).toEqual([{
    key: expect.stringMatching(/^[0-9a-f-]{36}$/),
    body: { amount: '1000', paid_on: '2026-12-05', method: '03', reference: 'TRX-1' },
  }])
  expect(payments(page).text()).toContain('Partially paid')
  expect(payments(page).get('[role="status"]').text()).toBe('The payment was recorded.')
  await vi.waitFor(() => expect(document.activeElement?.id).toBe('payments-heading'))
})

test('an empty reference is sent as nothing', async () => {
  const page = await openPage(unpaid)
  await openDialog(page, 'Record payment')
  await field(page, 'Payment method').setValue('01')
  await field(page, 'Reference').setValue('x')
  await field(page, 'Reference').setValue('')

  await page.get('dialog form').trigger('submit')

  await closed(page)
  expect(requests[0]?.body).toMatchObject({ reference: null })
})

test('a refused payment shows why beside the field and keeps the input', async () => {
  answerRecord(failWith(422, { message: 'Invalid.', errors: { amount: ['The amount cannot be more than the balance of RM 80.00.'] } }))
  const page = await openPage(partial)
  await openDialog(page, 'Record payment')
  await field(page, 'Amount (RM)').setValue('90')
  await field(page, 'Payment method').setValue('01')
  await field(page, 'Reference').setValue('Till 2')

  await page.get('dialog form').trigger('submit')

  await vi.waitFor(() => expect(errorBeside(page, 'Amount (RM)')).toBe('The amount cannot be more than the balance of RM 80.00.'))
  expect(page.get('dialog [role="alert"]').text()).toBe('The payment was not recorded. Check the marked fields.')
  expect(field(page, 'Amount (RM)').element.value).toBe('90')
  expect(field(page, 'Reference').element.value).toBe('Till 2')
  await vi.waitFor(() => expect(document.activeElement).toBe(field(page, 'Amount (RM)').element))
})

test('trying again after a lost answer sends the same key, and the next payment a new one', async () => {
  answerRecord(failWith(500, { message: 'Server Error' }))
  const page = await openPage(unpaid)
  await openDialog(page, 'Record payment')
  await page.get('dialog form').trigger('submit')
  await vi.waitFor(() => expect(page.get('dialog [role="alert"]').text()).toContain('could not be recorded'))
  await button(page, 'Cancel').trigger('click')
  await closed(page)

  answerRecord(() => ({ data: partial }))
  for (let turn = 0; turn < 2; turn++) {
    await openDialog(page, 'Record payment')
    await page.get('dialog form').trigger('submit')
    await closed(page)
  }

  expect(requests).toHaveLength(3)
  expect(requests[1]?.key).toBe(requests[0]?.key)
  expect(requests[2]?.key).not.toBe(requests[1]?.key)
})

test('a double click records one payment', async () => {
  let answer: (body: unknown) => void = () => {}
  answerRecord(() => new Promise((resolve) => {
    answer = resolve
  }))
  const page = await openPage(unpaid)
  await openDialog(page, 'Record payment')

  const form = page.get('dialog form').element
  form.dispatchEvent(new Event('submit', { cancelable: true }))
  form.dispatchEvent(new Event('submit', { cancelable: true }))
  await vi.waitFor(() => expect(requests).toHaveLength(1))
  await flushPromises()

  expect(requests).toHaveLength(1)
  answer({ data: partial })
  await closed(page)
})

test('a payment still shows when the browser closes the form while it is saved', async () => {
  let answer: (body: unknown) => void = () => {}
  answerRecord(() => new Promise((resolve) => {
    answer = resolve
  }))
  const page = await openPage(unpaid)
  await openDialog(page, 'Record payment')
  await page.get('dialog form').trigger('submit')
  await vi.waitFor(() => expect(requests).toHaveLength(1))

  await forceClose(page)
  expect(isOpen(page)).toBe(true)
  answer({ data: partial })

  await closed(page)
  expect(payments(page).text()).toContain('Partially paid')
  expect(payments(page).get('[role="status"]').text()).toBe('The payment was recorded.')
})

test('an error still shows when the browser closes the form while it is saved', async () => {
  let fail: () => void = () => {}
  answerRecord(async (event) => {
    await new Promise<void>((resolve) => {
      fail = resolve
    })
    return failWith(500, { message: 'Server Error' })(event)
  })
  const page = await openPage(unpaid)
  await openDialog(page, 'Record payment')
  await field(page, 'Reference').setValue('Till 2')
  await page.get('dialog form').trigger('submit')
  await vi.waitFor(() => expect(requests).toHaveLength(1))

  await forceClose(page)
  fail()

  await vi.waitFor(() => expect(page.get('dialog [role="alert"]').text()).toContain('could not be recorded'))
  expect(isOpen(page)).toBe(true)
  expect(field(page, 'Reference').element.value).toBe('Till 2')
  // Nothing is saved any more, so now it may close.
  await forceClose(page)
  await closed(page)
})

test('the payment date cannot be before 2000, such as when only 26 is typed as the year', async () => {
  const page = await openPage(unpaid)
  await openDialog(page, 'Record payment')

  expect(field(page, 'Payment date').attributes('min')).toBe('2000-01-01')
})

test('says what to do when the server recorded something else before', async () => {
  answerRecord(failWith(409, { message: 'Reload the page to see it.', reason: 'key_used' }))
  const page = await openPage(unpaid)
  await openDialog(page, 'Record payment')

  await page.get('dialog form').trigger('submit')

  await vi.waitFor(() => expect(page.get('dialog [role="alert"]').text()).toBe('Reload the page to see it.'))
})

test('voiding asks first, and then the payment no longer counts', async () => {
  const page = await openPage(partial)
  await openDialog(page, 'Void the payment of RM 1,000.00 on 5 Dec 2026')
  expect(page.get('dialog').text()).toContain('RM 1,000.00')
  expect(handlers.void).not.toHaveBeenCalled()

  await button(page, 'Void payment').trigger('click')

  await closed(page)
  expect(handlers.void).toHaveBeenCalledOnce()
  expect(payments(page).text()).toContain('Unpaid')
  expect(payments(page).text()).toContain('Voided')
  expect(payments(page).get('[role="status"]').text()).toBe('The payment was voided.')
  await vi.waitFor(() => expect(document.activeElement?.id).toBe('payments-heading'))
})

test('a voided payment still shows when the browser closes the question while it is voided', async () => {
  let answer: (body: unknown) => void = () => {}
  handlers.void.mockImplementation(() => new Promise((resolve) => {
    answer = resolve
  }))
  const page = await openPage(partial)
  await openDialog(page, 'Void the payment of RM 1,000.00 on 5 Dec 2026')
  await button(page, 'Void payment').trigger('click')
  await vi.waitFor(() => expect(handlers.void).toHaveBeenCalledOnce())

  await forceClose(page)
  expect(isOpen(page)).toBe(true)
  answer({ data: voided })

  await closed(page)
  expect(payments(page).text()).toContain('Unpaid')
  expect(payments(page).get('[role="status"]').text()).toBe('The payment was voided.')
})

test('cancelling keeps the payment', async () => {
  const page = await openPage(partial)
  await openDialog(page, 'Void the payment of RM 1,000.00 on 5 Dec 2026')

  await button(page, 'Cancel').trigger('click')

  await closed(page)
  expect(handlers.void).not.toHaveBeenCalled()
  expect(payments(page).text()).toContain('Partially paid')
})

test('says when a payment could not be voided', async () => {
  handlers.void.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await openPage(partial)
  await openDialog(page, 'Void the payment of RM 1,000.00 on 5 Dec 2026')

  await button(page, 'Void payment').trigger('click')

  await vi.waitFor(() => expect(page.get('dialog [role="alert"]').text()).toBe('The payment could not be voided. Try again.'))
  expect(payments(page).text()).toContain('Partially paid')
})
