import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { readBody, type H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import InvoicePage from '~/pages/companies/[company]/invoices/[invoice].vue'
import type { CancelOutcome } from '~/composables/useInvoiceForm'
import { errorBeside, failWith, field, forceClose, isOpen } from './support'

const companyPath = '/companies/01k00000000000000000company'
const pagePath = `${companyPath}/invoices/01k0000000000000000invoice`
const apiPath = `/api${pagePath}`

const party = {
  name: 'Kedai Maju', tin: 'C2584563200', sst_number: null, phone: '+60123456789', email: null, address_line_1: '12 Jalan Besar',
  address_line_2: null, address_line_3: null, postcode: '50480', city: 'Kuala Lumpur', state: '14', country_code: 'MYS',
}
const open = {
  until: null as string | null, is_too_late: false, requested_at: null as string | null, cancelled_at: null as string | null, reason: null as string | null,
}
const payment = { id: 'payment-1', amount: '80.00', paid_on: '2026-12-05', method: '03', reference: null, voided_at: null as string | null }
// 17:30 in UTC is already the next day in Malaysia.
const UNTIL = '2026-12-29T17:30:00.000000Z'

function invoiceWith(status: string, cancellation: Partial<typeof open> = {}, payments: typeof payment[] = [], outcome: CancelOutcome | null = null) {
  return {
    id: '01k0000000000000000invoice', number: 'INV-000001', status, version: 5, customer_id: 'customer-1', customer_name: 'Kedai Maju',
    issue_date: '2026-12-01', due_date: null, payment_terms: null, notes: null, round_to_five_sen: false,
    seller: party, buyer: party, lines: [], tax_subtotals: [],
    total_excluding_tax: '1000.00', total_tax: '80.00', total_including_tax: '1080.00', rounding: '0.00', total_payable: '1080.00',
    payment_status: status === 'cancelled' ? undefined : 'unpaid', amount_paid: '0.00', balance: '1080.00', payments,
    lhdn: { is_connected: true, uuid: 'DOCUMENT1', submitted_at: null, validated_at: null, errors: [], problem: null, retry_at: null, validation_link: null },
    cancellation: { ...open, ...cancellation }, cancel_outcome: outcome,
  }
}
const valid = invoiceWith('valid', { until: UNTIL })
const cancelled = invoiceWith('cancelled', { cancelled_at: '2026-12-27T02:00:00.000000Z', reason: 'Wrong buyer' })

const handlers = { show: vi.fn<(event: H3Event) => unknown>(), cancel: vi.fn<(event: H3Event) => unknown>() }
registerEndpoint(apiPath, { method: 'GET', handler: event => handlers.show(event) })
registerEndpoint(`${apiPath}/cancel`, { method: 'POST', handler: event => handlers.cancel(event) })
registerEndpoint(`/api${companyPath}/tax-rates`, {
  method: 'GET', handler: () => ({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } }),
})

let mounted: VueWrapper | undefined

async function openPage(invoice: unknown) {
  handlers.show.mockReturnValue({ data: invoice })
  // In the document, because focus only works there.
  const page = await mountSuspended(InvoicePage, { route: pagePath, attachTo: document.body })
  mounted = page
  await vi.waitFor(() => expect(page.text()).not.toContain('Loading'))
  await flushPromises()
  return page
}

const section = (page: VueWrapper) => page.get('section[aria-labelledby="cancellation-heading"]')
const textOf = (page: VueWrapper) => section(page).text().replace(/\s+/g, ' ')
const names = (page: VueWrapper) => page.findAll('button').map(item => item.text())

async function openDialog(invoice: unknown = valid) {
  const page = await openPage(invoice)
  await section(page).get('button').trigger('click')
  await vi.waitFor(() => expect(isOpen(page)).toBe(true))
  return page
}

async function submit(page: VueWrapper, reason = 'Wrong buyer') {
  await field(page, 'Reason').setValue(reason)
  await page.get('dialog form').trigger('submit')
}

beforeEach(() => {
  clearNuxtData()
  handlers.show.mockReset()
  handlers.cancel.mockReset().mockReturnValue({ data: cancelled })
})

afterEach(() => {
  mounted?.unmount()
  mounted = undefined
})

test('a valid invoice shows in Malaysian time until when it can be cancelled', async () => {
  const page = await openPage(valid)

  expect(textOf(page)).toMatch(/until 30 Dec(ember)? 2026.*1:30/)
  expect(names(page)).toContain('Cancel invoice')
})

test.each([
  ['valid', { until: null }, [], 'only for 72 hours', true],
  ['valid', { until: UNTIL, is_too_late: true }, [], 'Now it needs a credit note instead.', false],
  ['valid', { until: UNTIL }, [payment], 'Void them first', false],
  ['valid', { until: UNTIL }, [{ ...payment, voided_at: '2026-12-27T01:00:00.000000Z' }], 'LHDN allows cancelling this invoice until', true],
  ['invalid', {}, [], 'cancelled only in this app', true],
  ['rejected', {}, [], 'cancelled only in this app', true],
  ['queued', {}, [], 'cannot be cancelled yet', false],
  ['needs_reconciliation', {}, [], 'cannot be cancelled yet', false],
  ['submitted', {}, [], 'cannot be cancelled yet', false],
])('%s with %j and payments %j says "%s"', async (status, cancellation, payments, text, canCancel) => {
  const page = await openPage(invoiceWith(status, cancellation, payments))

  expect(textOf(page)).toContain(text)
  expect(names(page).includes('Cancel invoice')).toBe(canCancel)
})

test('cancels the invoice with its reason, and shows that', async () => {
  let body: unknown
  handlers.cancel.mockImplementation(async (event) => {
    body = await readBody(event)
    return { data: cancelled }
  })
  const page = await openDialog()
  expect(page.get('dialog').text()).toContain('Cancel invoice INV-000001?')
  expect(page.get('dialog').text()).toContain('This cannot be undone.')

  await submit(page)

  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
  expect(body).toEqual({ reason: 'Wrong buyer' })
  expect(section(page).get('[role="status"]').text()).toBe('The invoice was cancelled.')
  expect(textOf(page)).toContain('Reason: Wrong buyer')
  expect(document.activeElement?.id).toBe('cancellation-heading')
  expect(page.get('.details').text()).toContain('Cancelled')
  expect(names(page)).not.toContain('Cancel invoice')
  expect(names(page)).not.toContain('Record payment')
  expect(page.get('section[aria-labelledby="payments-heading"]').text()).not.toContain('Balance')
})

test('the reason is required, counted and limited', async () => {
  const page = await openDialog()
  expect(field(page, 'Reason').attributes()).toMatchObject({ required: '', maxlength: '300' })

  await field(page, 'Reason').setValue('Wrong')

  expect(page.get('#reason-hint').text()).toBe('5 of 300 characters. It is sent to LHDN.')
})

test('does not say that LHDN gets the reason when it has no valid copy', async () => {
  const page = await openDialog(invoiceWith('rejected'))

  expect(page.get('#reason-hint').text()).toBe('0 of 300 characters.')
  expect(page.get('dialog').text()).not.toContain('at LHDN')
})

test('shows what is wrong with the reason, and keeps it', async () => {
  handlers.cancel.mockImplementation(failWith(422, { message: 'x', errors: { reason: ['The reason field is required.'] } }))
  const page = await openDialog()

  await submit(page, '  ')

  await vi.waitFor(() => expect(errorBeside(page, 'Reason')).toBe('The reason field is required.'))
  expect(field(page, 'Reason').element.value).toBe('  ')
  expect(document.activeElement?.id).toBe('reason')
})

test('an unclear answer keeps the dialog and the reason, and the page then says so', async () => {
  handlers.cancel.mockImplementation(failWith(502, { message: 'LHDN gave no clear answer.' }))
  const page = await openDialog()
  handlers.show.mockReturnValue({ data: invoiceWith('valid', { until: UNTIL, requested_at: '2026-12-27T02:00:00.000000Z', reason: 'Wrong buyer' }) })

  await submit(page)

  await vi.waitFor(() => expect(page.get('dialog [role="alert"]').text()).toBe('LHDN gave no clear answer.'))
  expect(field(page, 'Reason').element.value).toBe('Wrong buyer')
  await vi.waitFor(() => expect(textOf(page)).toContain('The app goes on checking by itself.'))
  expect(isOpen(page)).toBe(true)
  expect(names(page)).toContain('Check with LHDN')
  expect(names(page)).not.toContain('Record payment')
})

test.each([
  ['before the deadline', { until: UNTIL }, /If it is still valid, cancel it again before 30 Dec(ember)? 2026.*1:30/, 'LHDN allows cancelling this invoice until'],
  ['while the deadline is not known', { until: null }, /cancel it again within 72 hours after LHDN found it valid\./, 'only for 72 hours'],
])('an unclear cancellation says %s that the app checks it, and that the user can too', async (_, cancellation, next, explanation) => {
  const page = await openPage(invoiceWith('valid', { requested_at: '2026-12-27T02:00:00.000000Z', ...cancellation }))

  expect(textOf(page)).toMatch(/The app asked LHDN on 27 Dec(ember)? 2026.*10:00.* to cancel this invoice, but got no clear answer\./)
  expect(textOf(page)).toContain('The app goes on checking by itself. You can also use “Check with LHDN”, from 2 minutes after the request.')
  expect(textOf(page)).toMatch(next)
  expect(textOf(page)).toContain(explanation)
  expect(names(page)).toEqual(expect.arrayContaining(['Check with LHDN', 'Cancel invoice']))
})

test('an unclear cancellation points to a credit note after the deadline, but only when the invoice is still valid', async () => {
  const page = await openPage(invoiceWith('valid', { requested_at: '2026-12-27T02:00:00.000000Z', until: UNTIL, is_too_late: true }))

  expect(textOf(page)).toContain('The app goes on checking by itself. You can also use “Check with LHDN”, from 2 minutes after the request.')
  expect(textOf(page)).toMatch(/LHDN allowed cancelling until 30 Dec(ember)? 2026.*1:30.*, so if this invoice is still valid, it needs a credit note instead\./)
  expect(textOf(page)).not.toContain('cancel it again')
  // It may be cancelled, so the page must not say already that it needs a credit note.
  expect(textOf(page)).not.toContain('Now it needs')
  expect(names(page)).toContain('Check with LHDN')
  expect(names(page)).not.toContain('Cancel invoice')
})

test('says that the app stopped checking, and that the user can still do it', async () => {
  const page = await openPage(invoiceWith(
    'valid', { requested_at: '2026-12-27T02:00:00.000000Z', until: UNTIL, is_too_late: true }, [], { type: 'cancel_check_stopped', at: '2026-12-30T18:00:00.000000Z' },
  ))

  expect(textOf(page)).toMatch(/The app stopped checking on 31 Dec(ember)? 2026.*2:00.*\. Use “Check with LHDN” to find out\./)
  expect(textOf(page)).toContain('if this invoice is still valid, it needs a credit note instead.')
  expect(textOf(page)).not.toContain('goes on checking')
  expect(names(page)).toContain('Check with LHDN')
})

test.each([
  ['before the deadline', { until: UNTIL }, 'LHDN allows cancelling this invoice until', true],
  ['after the deadline', { until: UNTIL, is_too_late: true }, 'Now it needs a credit note instead.', false],
])('says %s that LHDN did not cancel it, and what is next', async (_, cancellation, next, canCancel) => {
  const page = await openPage(invoiceWith('valid', cancellation, [], { type: 'not_cancelled', at: '2026-12-27T02:02:00.000000Z' }))

  expect(textOf(page)).toMatch(/LHDN did not cancel this invoice\. A check on 27 Dec(ember)? 2026.*10:02.* found that it is still valid\./)
  expect(textOf(page)).toContain(next)
  expect(textOf(page)).not.toContain('no clear answer')
  expect(names(page).includes('Cancel invoice')).toBe(canCancel)
})

test('says when LHDN could not be asked, and does not show the invoice as being cancelled', async () => {
  handlers.cancel.mockImplementation(failWith(503, { message: 'The app cannot ask LHDN right now.' }))
  const page = await openDialog()

  await submit(page)

  await vi.waitFor(() => expect(page.get('dialog [role="alert"]').text()).toBe('The app cannot ask LHDN right now.'))
  await vi.waitFor(() => expect(handlers.show).toHaveBeenCalledTimes(2))
  await flushPromises()
  expect(field(page, 'Reason').element.value).toBe('Wrong buyer')
  expect(textOf(page)).not.toContain('got no clear answer')
  expect(names(page)).toContain('Record payment')
})

test('says why it was refused, also when the page cannot be loaded again', async () => {
  handlers.cancel.mockImplementation(failWith(409, { message: 'This invoice has payments.' }))
  const page = await openDialog()
  handlers.show.mockImplementation(failWith(500, {}))

  await submit(page)

  await vi.waitFor(() => expect(page.get('dialog [role="alert"]').text()).toBe('This invoice has payments.'))
  await flushPromises()
  expect(isOpen(page)).toBe(true)
})

test('stays open and sends once while it waits for the answer', async () => {
  let answer = (_: unknown) => {}
  handlers.cancel.mockReturnValue(new Promise((resolve) => {
    answer = resolve
  }))
  const page = await openDialog()
  await submit(page)
  await page.get('dialog form').trigger('submit')

  const escape = new Event('cancel', { cancelable: true })
  page.get('dialog').element.dispatchEvent(escape)
  expect(escape.defaultPrevented).toBe(true)
  await forceClose(page)
  expect(isOpen(page)).toBe(true)

  answer({ data: cancelled })
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
  expect(handlers.cancel).toHaveBeenCalledTimes(1)
})

test('keeping the invoice sends nothing', async () => {
  const page = await openDialog()

  await page.findAll('dialog button').find(item => item.text() === 'Keep invoice')!.trigger('click')

  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
  expect(handlers.cancel).not.toHaveBeenCalled()
})

test('a cancelled invoice with payments says what to do, and they can be voided', async () => {
  const page = await openPage(invoiceWith('cancelled', { cancelled_at: '2026-12-27T02:00:00.000000Z' }, [payment]))

  expect(textOf(page)).toContain('It still has payments.')
  expect(textOf(page)).not.toContain('Reason:')
  expect(names(page)).toContain('Void')
})
