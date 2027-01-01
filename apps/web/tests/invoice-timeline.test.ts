import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import InvoicePage from '~/pages/companies/[company]/invoices/[invoice].vue'
import type { InvoiceEvent } from '~/composables/useInvoiceForm'

const companyPath = '/companies/01k00000000000000000company'
const pagePath = `${companyPath}/invoices/01k0000000000000000invoice`

const invoice = {
  id: '01k0000000000000000invoice', number: 'INV-000001', status: 'valid', version: 5, customer_id: 'customer-1', customer_name: 'Kedai Maju',
  issue_date: '2026-12-29', due_date: null, payment_terms: null, notes: null, round_to_five_sen: false, lines: [] as unknown[], tax_subtotals: [],
  total_excluding_tax: '100.00', total_tax: '0.00', total_including_tax: '100.00', rounding: '0.00', total_payable: '100.00',
}
const line = {
  product_id: null, product_sku: null, description: 'Cable', classification_code: '022', unit_code: 'MTR', quantity: '1.0000', unit_price: '100.0000',
  discount: '0.00', tax_rate_id: null, tax_name: 'No tax', tax_exemption_reason: null, taxable: '100.00', tax: '0.00', total: '100.00',
}

let shown: unknown
registerEndpoint(`/api${pagePath}`, { method: 'GET', handler: () => ({ data: shown }) })
registerEndpoint(`/api${companyPath}/tax-rates`, {
  method: 'GET', handler: () => ({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } }),
})

let mounted: VueWrapper | undefined

async function openPage(timeline: InvoiceEvent[] | undefined, changes = {}) {
  shown = { ...invoice, timeline, ...changes }
  const page = await mountSuspended(InvoicePage, { route: pagePath, attachTo: document.body })
  mounted = page
  await vi.waitFor(() => expect(page.text()).not.toContain('Loading'))
  await flushPromises()
  return page
}

const events = (page: VueWrapper) => page.get('section[aria-labelledby="history-heading"]').findAll('li')
  .map(item => [item.get('time'), item.get('span')].map(part => part.text().replace(/\s+/g, ' ')).join(' '))
const at = '2026-12-29T07:02:00.000000Z'

beforeEach(() => clearNuxtData())

afterEach(() => {
  mounted?.unmount()
  mounted = undefined
})

test('shows each event in Malaysian time, and who did it when it was a person', async () => {
  const page = await openPage([
    { type: 'issued', at, by: 'Aminah' },
    // Already the 30th in Malaysia.
    { type: 'submitted', at: '2026-12-29T16:30:00.000000Z', by: null },
  ])

  expect(events(page)).toEqual(['29 Dec 2026, 3:02 pm Issued by Aminah', '30 Dec 2026, 12:30 am Submitted'])
  expect(page.get('section[aria-labelledby="history-heading"] time').attributes('datetime')).toBe(at)
})

test.each<[Partial<InvoiceEvent> & Pick<InvoiceEvent, 'type'>, string]>([
  [{ type: 'send_requested', by: 'Farid' }, 'Asked to send again by Farid'],
  [{ type: 'valid' }, 'Valid'],
  [{ type: 'invalid' }, 'Invalid'],
  [{ type: 'rejected' }, 'Rejected'],
  [{ type: 'corrected' }, 'Corrected'],
  [{ type: 'needs_reconciliation' }, 'Reconciliation Required'],
  [{ type: 'cancel_requested', by: 'Farid' }, 'Asked to cancel by Farid'],
  [{ type: 'cancel_not_sent' }, 'Not sent: the app could not ask LHDN'],
  [{ type: 'not_cancelled' }, 'Not cancelled: still valid at LHDN'],
  [{ type: 'cancel_check_stopped' }, 'Stopped checking: LHDN gave no clear answer'],
  [{ type: 'cancelled', by: 'Farid' }, 'Cancelled by Farid'],
  [{ type: 'payment_recorded', by: 'Farid', amount: '1000.00' }, 'Payment of RM 1,000.00 recorded by Farid'],
  [{ type: 'payment_voided', by: 'Farid', amount: '1000.00' }, 'Payment of RM 1,000.00 voided by Farid'],
  [{ type: 'sent', attempts: 1, last_at: at }, 'Sent to LHDN'],
  [{ type: 'sent', attempts: 12, last_at: '2026-12-29T07:40:00.000000Z' }, 'Sent to LHDN, 12 attempts, last at 3:40 pm'],
  // The next day in Malaysia, although it is the same day in UTC.
  [{ type: 'sent', attempts: 12, last_at: '2026-12-29T16:30:00.000000Z' }, 'Sent to LHDN, 12 attempts, last at 30 Dec 2026, 12:30 am'],
])('%j reads as "%s"', async (event, text) => {
  const page = await openPage([{ at, by: null, ...event }])

  expect(events(page)).toEqual([`29 Dec 2026, 3:02 pm ${text}`])
})

test('an answer without a timeline shows no history', async () => {
  const page = await openPage(undefined)

  expect(page.text()).not.toContain('History')
})

test('T-29: HTML in a description or a name shows as text and creates nothing', async () => {
  const evil = '<script>window.hacked = true</script><img src="x" onerror="window.hacked = true">'
  const page = await openPage([{ type: 'issued', at, by: evil }], { lines: [{ ...line, description: evil }] })

  expect(page.get('td + th').text()).toBe(evil)
  expect(events(page)).toEqual([`29 Dec 2026, 3:02 pm Issued by ${evil}`])
  expect(page.findAll('script, img')).toEqual([])
  expect(window).not.toHaveProperty('hacked')
})
