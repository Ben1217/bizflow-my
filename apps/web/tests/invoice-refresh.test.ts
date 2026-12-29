import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import type { H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import InvoicePage from '~/pages/companies/[company]/invoices/[invoice].vue'
import { failWith, field, isOpen } from './support'

const companyPath = '/companies/01k00000000000000000company'
const pagePath = `${companyPath}/invoices/01k0000000000000000invoice`
const apiPath = `/api${pagePath}`

const lhdn = { is_connected: true, uuid: null, submitted_at: null, validated_at: null, errors: [], problem: null, retry_at: null, attention: null, validation_link: null }

function invoiceWith(status: string, submission = {}, changes = {}) {
  return {
    id: '01k0000000000000000invoice', number: 'INV-000001', status, version: 5, customer_id: 'customer-1', customer_name: 'Kedai Maju',
    issue_date: '2026-12-29', due_date: null, payment_terms: null, notes: null, round_to_five_sen: false, lines: [], tax_subtotals: [],
    total_excluding_tax: '100.00', total_tax: '0.00', total_including_tax: '100.00', rounding: '0.00', total_payable: '100.00',
    payment_status: 'unpaid', amount_paid: '0.00', balance: '100.00', payments: [] as unknown[], lhdn: { ...lhdn, ...submission }, ...changes,
  }
}
const paid = invoiceWith('queued', {}, { payment_status: 'paid', amount_paid: '100.00', balance: '0.00' })

const handlers = {
  show: vi.fn<(event: H3Event) => unknown>(),
  check: vi.fn<(event: H3Event) => unknown>(),
  send: vi.fn<(event: H3Event) => unknown>(),
  record: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(apiPath, { method: 'GET', handler: event => handlers.show(event) })
registerEndpoint(`${apiPath}/check`, { method: 'POST', handler: event => handlers.check(event) })
registerEndpoint(`${apiPath}/send`, { method: 'POST', handler: event => handlers.send(event) })
registerEndpoint(`${apiPath}/payments`, { method: 'POST', handler: event => handlers.record(event) })
registerEndpoint(`/api${companyPath}/tax-rates`, {
  method: 'GET', handler: () => ({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } }),
})

let mounted: VueWrapper | undefined

const answer = (invoice: unknown) => handlers.show.mockReturnValue({ data: invoice })

async function openPage(invoice: unknown) {
  // The page cannot be mounted while the clock stands still, so the invoice only arrives after that.
  let load = (_: unknown) => {}
  handlers.show.mockImplementation(() => new Promise(resolve => load = resolve))
  const page = await mountSuspended(InvoicePage, { route: pagePath, attachTo: document.body })
  mounted = page
  await vi.waitFor(() => expect(handlers.show).toHaveBeenCalled())
  vi.useFakeTimers({ now: new Date('2026-12-29T07:00:00Z'), toFake: ['setTimeout', 'clearTimeout', 'Date'] })
  load({ data: invoice })
  await settle()
  answer(invoice)
  expect(page.text()).not.toContain('Loading')
  handlers.show.mockClear()
  return page
}

/** Lets requests finish without moving the clock, which only has the timers of the page. */
async function settle() {
  for (let turn = 0; turn < 10; turn++) {
    await new Promise(resolve => setImmediate(resolve))
    await flushPromises()
  }
}

async function pass(seconds: number) {
  await vi.advanceTimersByTimeAsync(seconds * 1000)
  await settle()
}

function setHidden(isHidden: boolean) {
  vi.spyOn(document, 'hidden', 'get').mockReturnValue(isHidden)
  document.dispatchEvent(new Event('visibilitychange'))
}

const status = (page: VueWrapper) => page.get('.details dd').text()
const refreshes = () => handlers.show.mock.calls.length

function button(page: VueWrapper, name: string) {
  const match = page.findAll('button').find(item => item.text() === name)
  if (!match) {
    throw new Error(`No button is called "${name}".`)
  }
  return match
}

beforeEach(() => {
  clearNuxtData()
  Object.values(handlers).forEach(handler => handler.mockReset())
})

afterEach(() => {
  mounted?.unmount()
  mounted = undefined
  vi.restoreAllMocks()
  vi.useRealTimers()
})

test('an invoice becomes valid without touching the page, and LHDN is never asked', async () => {
  const page = await openPage(invoiceWith('queued'))

  answer(invoiceWith('submitted'))
  await pass(4)
  expect(refreshes()).toBe(0)
  await pass(1)
  expect(status(page)).toBe('Submitted')

  answer(invoiceWith('valid'))
  await pass(5)
  expect(status(page)).toBe('Valid')
  expect(page.get('section[aria-labelledby="lhdn-heading"] [role="status"]').text()).toBe('The status is now Valid.')

  await pass(600)
  expect(refreshes()).toBe(2)
  expect(handlers.check).not.toHaveBeenCalled()
})

test('refreshes every 5 seconds for 2 minutes, and then every 30 seconds', async () => {
  await openPage(invoiceWith('queued'))

  for (let turn = 1; turn <= 24; turn++) {
    await pass(5)
    expect(refreshes()).toBe(turn)
  }
  await pass(29)
  expect(refreshes()).toBe(24)
  await pass(1)
  expect(refreshes()).toBe(25)
  await pass(30)
  expect(refreshes()).toBe(26)
})

test('a new status brings back the 5 seconds', async () => {
  await openPage(invoiceWith('queued'))
  for (let turn = 1; turn <= 24; turn++) {
    await pass(5)
  }

  answer(invoiceWith('submitted'))
  await pass(30)
  await pass(5)

  expect(refreshes()).toBe(26)
})

test('sending it again brings back the 5 seconds, also when it stays queued', async () => {
  const page = await openPage(invoiceWith('queued'))
  for (let turn = 1; turn <= 24; turn++) {
    await pass(5)
  }
  handlers.send.mockReturnValue({ data: invoiceWith('queued') })
  await button(page, 'Send to LHDN').trigger('click')
  await settle()

  await pass(5)

  expect(refreshes()).toBe(25)
})

test.each(['valid', 'invalid', 'rejected', 'cancelled', 'needs_reconciliation'])('a %s invoice is not refreshed', async (state) => {
  await openPage(invoiceWith(state))

  await pass(60)

  expect(refreshes()).toBe(0)
})

test.each([{ attention: 'login_refused' }, { attention: 'timed_out' }, { is_connected: false }])('stops when the user is needed: %j', async (submission) => {
  await openPage(invoiceWith('queued'))
  answer(invoiceWith('queued', submission))

  await pass(5)
  await pass(60)

  expect(refreshes()).toBe(1)
})

test('sending an invoice that needed attention starts the refresh', async () => {
  const page = await openPage(invoiceWith('queued', { attention: 'timed_out' }))
  handlers.send.mockReturnValue({ data: invoiceWith('queued') })

  await button(page, 'Send to LHDN').trigger('click')
  await settle()
  await pass(5)

  expect(refreshes()).toBe(1)
})

test('stops while the tab is hidden, and refreshes at once when it is shown again', async () => {
  await openPage(invoiceWith('queued'))

  setHidden(true)
  await pass(60)
  expect(refreshes()).toBe(0)

  setHidden(false)
  await settle()
  expect(refreshes()).toBe(1)
  await pass(5)
  expect(refreshes()).toBe(2)
})

test('showing the tab of a finished invoice asks for nothing', async () => {
  await openPage(invoiceWith('valid'))

  setHidden(true)
  setHidden(false)
  await settle()

  expect(refreshes()).toBe(0)
})

test('stops when the user leaves the page', async () => {
  const page = await openPage(invoiceWith('queued'))

  page.unmount()
  mounted = undefined
  await pass(60)
  setHidden(false)
  await settle()

  expect(refreshes()).toBe(0)
})

test('never has two requests at once', async () => {
  let finish = (_: unknown) => {}
  await openPage(invoiceWith('queued'))
  handlers.show.mockImplementation(() => new Promise(resolve => finish = resolve))

  await pass(5)
  await pass(8)
  setHidden(true)
  setHidden(false)
  await settle()
  expect(refreshes()).toBe(1)

  finish({ data: invoiceWith('queued') })
  await settle()
  await pass(5)
  expect(refreshes()).toBe(2)
})

test('a failed refresh leaves the page as it is, and the next one works', async () => {
  const page = await openPage(invoiceWith('queued'))
  handlers.show.mockImplementation(failWith(500, {}))
  await pass(5)
  expect(refreshes()).toBe(1)
  expect(status(page)).toBe('Queued')
  expect(page.findAll('[role="alert"]')).toEqual([])

  answer(invoiceWith('valid'))
  await pass(5)

  expect(status(page)).toBe('Valid')
})

test.each([401, 403, 404])('stops when the server answers %i', async (code) => {
  await openPage(invoiceWith('queued'))
  handlers.show.mockImplementation(failWith(code, {}))

  await pass(5)
  await pass(60)

  expect(refreshes()).toBe(1)
})

test('an open dialog stays open with what the user typed', async () => {
  const page = await openPage(invoiceWith('queued'))
  await button(page, 'Record payment').trigger('click')
  await field(page, 'Amount (RM)').setValue('12.34')
  await field(page, 'Reference').setValue('TRX-9')

  answer(invoiceWith('valid'))
  await pass(5)

  expect(status(page)).toBe('Valid')
  expect(isOpen(page)).toBe(true)
  expect(field(page, 'Amount (RM)').element.value).toBe('12.34')
  expect(field(page, 'Reference').element.value).toBe('TRX-9')
})

test('an answer that was asked for before a payment does not hide the payment', async () => {
  let finish = (_: unknown) => {}
  const page = await openPage(invoiceWith('queued'))
  handlers.show.mockImplementation(() => new Promise(resolve => finish = resolve))
  await pass(5)
  handlers.record.mockReturnValue({ data: paid })
  await button(page, 'Record payment').trigger('click')
  await field(page, 'Payment method').setValue('03')
  await page.get('dialog form').trigger('submit')
  await settle()
  expect(page.text()).toContain('RM 0.00')

  finish({ data: invoiceWith('queued') })
  await settle()

  expect(page.get('section[aria-labelledby="payments-heading"]').text()).toContain('Paid')
  expect(page.get('section[aria-labelledby="payments-heading"]').text()).not.toContain('Unpaid')
})

test('the focus moves only when the button that has it is gone', async () => {
  const page = await openPage(invoiceWith('queued'))
  button(page, 'Record payment').element.focus()
  answer(invoiceWith('submitted'))
  await pass(5)
  expect(document.activeElement?.textContent?.trim()).toBe('Record payment')

  button(page, 'Check with LHDN').element.focus()
  answer(invoiceWith('invalid'))
  await pass(5)
  expect(document.activeElement?.id).toBe('lhdn-heading')
})
