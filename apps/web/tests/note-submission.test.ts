import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import type { H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import CreditNotePage from '~/pages/companies/[company]/credit-notes/[creditNote].vue'
import DebitNotePage from '~/pages/companies/[company]/debit-notes/[debitNote].vue'
import { useJustIssuedNote } from '~/composables/useNote'
import InvoicePage from '~/pages/companies/[company]/invoices/[invoice].vue'
import { failWith, field } from './support'

const companyPath = '/companies/01k00000000000000000company'
const invoiceId = '01k0000000000000000invoice'
const noteId = '01k000000000000000000note'
const invoicePath = `${companyPath}/invoices/${invoiceId}`

const kinds = {
  'credit note': { page: CreditNotePage, path: `${companyPath}/credit-notes/${noteId}`, number: 'CN-000001', listedIn: 'credit_notes' },
  'debit note': { page: DebitNotePage, path: `${companyPath}/debit-notes/${noteId}`, number: 'DN-000001', listedIn: 'debit_notes' },
} as const
type Kind = keyof typeof kinds
const bothKinds: Kind[] = ['credit note', 'debit note']

const party = {
  name: 'Kedai Maju', tin: 'C2584563200', sst_number: null, phone: null, email: null, address_line_1: null, address_line_2: null,
  address_line_3: null, postcode: null, city: null, state: null, country_code: null,
}
const lhdn = {
  is_connected: true, uuid: null, submitted_at: null, validated_at: null, validation_link: null, errors: [] as unknown[],
  problem: null, retry_at: null, attention: null,
}
const accepted = { uuid: 'NOTE1', submitted_at: '2026-12-27T02:00:00Z' }
const reasons = { errors: [{ code: 'CF321', message: 'Issue date is wrong' }] }

const noteWith = (kind: Kind, status: string, submission = {}, changes = {}) => ({
  id: noteId, number: kinds[kind].number, status, version: 1, reason: 'Damaged', issue_date: '2026-12-27',
  invoice: { id: invoiceId, number: 'INV-000001', status: 'valid' }, customer_name: 'Kedai Maju', seller: party, buyer: party, lines: [],
  tax_subtotals: [], total_excluding_tax: '20.00', total_tax: '1.60', total_including_tax: '21.60', rounding: '0.00', total_payable: '21.60',
  cancelled_at: null, cancel_reason: null, cancel_requested_at: null, cancel_outcome: null, cancellable_until: null, is_too_late_to_cancel: false,
  lhdn: { ...lhdn, ...submission }, ...changes,
})
const listedNote = (kind: Kind, status: string, changes = {}) => (
  { id: noteId, number: kinds[kind].number, status, issue_date: '2026-12-27', total_payable: '21.60', ...changes }
)
const invoiceWith = (changes = {}) => ({
  id: invoiceId, number: 'INV-000001', status: 'valid', version: 5, customer_id: 'customer-1', customer_name: 'Kedai Maju',
  issue_date: '2026-12-01', due_date: null, payment_terms: null, notes: null, round_to_five_sen: false, lines: [], tax_subtotals: [],
  total_excluding_tax: '100.00', total_tax: '8.00', total_including_tax: '108.00', rounding: '0.00', total_payable: '108.00',
  payment_status: 'unpaid', amount_paid: '0.00', amount_credited: '0.00', amount_debited: '0.00', balance: '108.00', refund_due: '0.00',
  payments: [], credit_notes: [], debit_notes: [], credit_left: [], ...changes,
})

const handlers = {
  show: vi.fn<(event: H3Event) => unknown>(), send: vi.fn<(event: H3Event) => unknown>(), check: vi.fn<(event: H3Event) => unknown>(),
  cancel: vi.fn<(event: H3Event) => unknown>(), invoice: vi.fn<(event: H3Event) => unknown>(),
}
for (const { path } of Object.values(kinds)) {
  registerEndpoint(`/api${path}`, { method: 'GET', handler: event => handlers.show(event) })
  for (const action of ['send', 'check', 'cancel'] as const) {
    registerEndpoint(`/api${path}/${action}`, { method: 'POST', handler: event => handlers[action](event) })
  }
}
registerEndpoint(`/api${invoicePath}`, { method: 'GET', handler: event => handlers.invoice(event) })
registerEndpoint(`/api${companyPath}/tax-rates`, {
  method: 'GET', handler: () => ({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } }),
})

let mounted: VueWrapper | undefined

async function open(component: Parameters<typeof mountSuspended>[0], route: string) {
  // In the document, because focus only works there.
  const page = await mountSuspended(component, { route, attachTo: document.body })
  mounted = page
  await vi.waitFor(() => expect(page.text()).not.toContain('Loading'))
  await flushPromises()
  return page
}
async function openNote(kind: Kind, note: unknown) {
  handlers.show.mockReturnValue({ data: note })
  return open(kinds[kind].page, kinds[kind].path)
}
async function openInvoice(invoice: unknown) {
  handlers.invoice.mockReturnValue({ data: invoice })
  return open(InvoicePage, invoicePath)
}

const textOf = (part: DOMWrapper<Element> | VueWrapper) => part.text().replace(/\s+/g, ' ')
const lhdnOf = (page: VueWrapper) => page.get('section[aria-labelledby="lhdn-heading"]')
const cancellationOf = (page: VueWrapper) => page.get('section[aria-labelledby="note-cancellation-heading"]')
const buttonsOf = (part: DOMWrapper<Element> | VueWrapper) => part.findAll('button').map(item => item.text())
const click = (page: VueWrapper, name: string) => page.findAll('button').find(item => item.text() === name)!.trigger('click')

async function cancelNote(page: VueWrapper, kind: Kind) {
  await click(page, `Cancel ${kind}`)
  await field(page, 'Reason').setValue('Entered by mistake')
  await page.get('dialog form').trigger('submit')
}

beforeEach(() => {
  clearNuxtData()
  Object.values(handlers).forEach(handler => handler.mockReset())
})

afterEach(() => {
  vi.useRealTimers()
  mounted?.unmount()
  mounted = undefined
})

test.each(bothKinds)('a valid %s shows its LHDN ID and link, and until when it can be cancelled', async (kind) => {
  const page = await openNote(kind, noteWith(kind, 'valid', {
    ...accepted, validated_at: '2026-12-27T02:00:03Z', validation_link: 'https://portal.test/NOTE1/share/LONG2',
  }, { cancellable_until: '2026-12-30T02:00:03Z' }))

  const section = lhdnOf(page)
  expect(textOf(section)).toContain(`LHDN confirmed that this ${kind} is valid`)
  expect(textOf(section)).toContain('LHDN document ID: NOTE1')
  expect(section.get('a').attributes()).toMatchObject({ href: 'https://portal.test/NOTE1/share/LONG2', rel: 'noopener noreferrer' })
  expect(textOf(cancellationOf(page))).toContain(`LHDN allows cancelling this ${kind} until 30 Dec 2026`)
  expect(buttonsOf(cancellationOf(page))).toEqual([`Cancel ${kind}`])
  expect(textOf(section)).not.toContain('invoice')
})

test.each(bothKinds.flatMap(kind => [[kind, 'rejected'], [kind, 'invalid']] as [Kind, string][]))(
  'a %s that is %s says that LHDN refused it, why, and what to do next', async (kind, status) => {
    const page = await openNote(kind, noteWith(kind, status, status === 'invalid' ? { ...accepted, ...reasons } : reasons))

    const next = textOf(page.get('.refused'))
    expect(next).toContain(`LHDN refused this ${kind}, but it still counts on invoice INV-000001.`)
    expect(next).toContain(`Cancel it below, and then issue a new ${kind}.`)
    expect(textOf(lhdnOf(page))).toContain('Issue date is wrong (CF321)')
    // The server does not send it again either.
    expect(buttonsOf(lhdnOf(page))).toEqual([])
    expect(textOf(cancellationOf(page))).toContain(`LHDN has no valid copy of this ${kind}, so it is cancelled only in this app.`)

    handlers.cancel.mockReturnValue({ data: noteWith(kind, 'cancelled', reasons, { cancelled_at: '2026-12-27T03:00:00Z', cancel_reason: 'Entered by mistake' }) })
    await cancelNote(page, kind)
    await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
    expect(page.find('.refused').exists()).toBe(false)
    const link = cancellationOf(page).findAll('a').find(item => item.text() === `Create a new ${kind}`)
    expect(link?.attributes('href')).toBe(`${companyPath}/${kind.replace(' ', '-')}s/new?invoice=${invoiceId}`)
  })

test.each(bothKinds.flatMap(kind => [[kind, 'rejected'], [kind, 'invalid']] as [Kind, string][]))(
  'the invoice says at its top that LHDN refused its %s (%s), and what to do next', async (kind, status) => {
    const page = await openInvoice(invoiceWith({ [kinds[kind].listedIn]: [listedNote(kind, status)] }))

    const message = page.get('.refused-notes')
    expect(textOf(message)).toContain(`LHDN refused ${kind} ${kinds[kind].number}, but it still counts on this invoice.`)
    expect(textOf(message)).toContain('Open it to see why, cancel it there, and then issue a new one.')
    expect(message.findAll('a').map(link => link.attributes('href'))).toEqual([kinds[kind].path])
    // Before anything else about the invoice.
    expect(page.html().indexOf('refused-notes')).toBeLessThan(page.html().indexOf('Issue date'))
    expect(page.findAll('tbody .status').map(textOf)).toEqual([status === 'invalid' ? 'Invalid' : 'Rejected'])
  })

test('the invoice names every refused note, and no other one', async () => {
  const page = await openInvoice(invoiceWith({
    credit_notes: [listedNote('credit note', 'rejected'), listedNote('credit note', 'valid', { id: 'other', number: 'CN-000002' })],
    debit_notes: [listedNote('debit note', 'invalid'), listedNote('debit note', 'cancelled', { id: 'gone', number: 'DN-000002' })],
  }))

  expect(page.findAll('.refused-notes a').map(textOf)).toEqual(['credit note CN-000001', 'debit note DN-000001'])
})

test.each([
  ['its notes are fine', { credit_notes: [listedNote('credit note', 'valid')] }],
  ['the invoice is cancelled, so nothing counts', { status: 'cancelled', credit_notes: [listedNote('credit note', 'rejected')] }],
])('the invoice says nothing about refused notes when %s', async (_, changes) => {
  const page = await openInvoice(invoiceWith(changes))

  expect(page.find('.refused-notes').exists()).toBe(false)
})

test.each(bothKinds)('a %s from before the app sent them has a button for it', async (kind) => {
  handlers.send.mockReturnValue({ data: noteWith(kind, 'queued') })
  const page = await openNote(kind, noteWith(kind, 'not_sent'))
  expect(textOf(cancellationOf(page))).toContain('It can be cancelled in this app, because LHDN does not have it yet.')

  await click(page, 'Send to LHDN')

  await vi.waitFor(() => expect(textOf(lhdnOf(page))).toContain(`The ${kind} is being sent. This page shows the result by itself.`))
  expect(handlers.send).toHaveBeenCalledTimes(1)
  expect(textOf(page.get('.details'))).toContain('Queued')
})

test.each(bothKinds.flatMap(kind => ['queued', 'submitted', 'needs_reconciliation'].map(status => [kind, status] as [Kind, string])))(
  'a %s that is %s cannot be cancelled yet', async (kind, status) => {
    const page = await openNote(kind, noteWith(kind, status))

    expect(textOf(cancellationOf(page))).toContain(`This ${kind} cannot be cancelled now, because LHDN may be receiving or checking it.`)
    expect(buttonsOf(cancellationOf(page))).toEqual([])
  })

test.each([['credit note', 'debit note'], ['debit note', 'credit note']] as [Kind, Kind][])(
  'after 72 hours a %s cannot be cancelled, and a %s can make up for it', async (kind, other) => {
    const page = await openNote(kind, noteWith(kind, 'valid', accepted, { cancellable_until: '2026-12-30T02:00:03Z', is_too_late_to_cancel: true }))

    expect(textOf(cancellationOf(page))).toContain(`LHDN allowed cancelling this ${kind} until 30 Dec 2026`)
    expect(textOf(cancellationOf(page))).toContain(`To reverse it, issue a ${other} for the same amount against the original invoice, INV-000001.`)
    expect(buttonsOf(cancellationOf(page))).toEqual([])
  })

test.each(bothKinds)('cancelling a valid %s says that LHDN is told, and an unclear answer shows on the page', async (kind) => {
  const message = `LHDN gave no clear answer, so the ${kind} may be cancelled there. Check with LHDN in a few minutes.`
  handlers.cancel.mockImplementation(failWith(502, { message }))
  const page = await openNote(kind, noteWith(kind, 'valid', accepted))
  await click(page, `Cancel ${kind}`)
  expect(textOf(page.get('dialog'))).toContain('It is cancelled at LHDN and in this app.')
  expect(textOf(page.get('dialog'))).toContain('It is sent to LHDN.')
  handlers.show.mockReturnValue({ data: noteWith(kind, 'valid', accepted, { cancel_requested_at: '2026-12-27T02:10:00Z' }) })

  await field(page, 'Reason').setValue('Entered by mistake')
  await page.get('dialog form').trigger('submit')

  await vi.waitFor(() => expect(textOf(page.get('dialog [role="alert"]'))).toBe(message))
  await vi.waitFor(() => expect(textOf(cancellationOf(page))).toContain('to cancel this note, but got no clear answer. The app goes on checking by itself.'))
})

test.each(bothKinds)('an unclear cancellation of a %s says before the deadline that the app checks it, and that the user can too', async (kind) => {
  const page = await openNote(kind, noteWith(kind, 'valid', accepted, { cancel_requested_at: '2026-12-27T02:10:00Z', cancellable_until: '2026-12-30T02:00:03Z' }))

  const text = textOf(cancellationOf(page))
  expect(text).toContain('to cancel this note, but got no clear answer. The app goes on checking by itself. You can also use “Check with LHDN”, from 2 minutes after the request.')
  expect(text).toMatch(/If it is still valid, cancel it again before 30 Dec(ember)? 2026.*10:00/)
  expect(buttonsOf(cancellationOf(page))).toEqual([`Cancel ${kind}`])
})

test.each([['credit note', 'debit note'], ['debit note', 'credit note']] as [Kind, Kind][])(
  'an unclear cancellation of a %s points to a %s after the deadline', async (kind, other) => {
    const page = await openNote(kind, noteWith(kind, 'valid', accepted, {
      cancel_requested_at: '2026-12-27T02:10:00Z', cancellable_until: '2026-12-30T02:00:03Z', is_too_late_to_cancel: true,
    }))

    const text = textOf(cancellationOf(page))
    expect(text).toContain('The app goes on checking by itself. You can also use “Check with LHDN”, from 2 minutes after the request.')
    expect(text).toMatch(/LHDN allowed cancelling until 30 Dec(ember)? 2026/)
    expect(text).toContain(`, so if this note is still valid, issue a ${other} for the same amount against the original invoice, INV-000001, to reverse it.`)
    expect(text).not.toContain('cancel it again')
    expect(text).not.toContain('To reverse it')
    expect(buttonsOf(cancellationOf(page))).toEqual([])
  })

test.each(bothKinds)('a %s says that the app stopped checking its cancellation', async (kind) => {
  const page = await openNote(kind, noteWith(kind, 'valid', accepted, {
    cancel_requested_at: '2026-12-27T02:10:00Z', cancellable_until: '2026-12-30T02:00:03Z', is_too_late_to_cancel: true,
    cancel_outcome: { type: 'cancel_check_stopped', at: '2026-12-31T02:00:00Z' },
  }))

  expect(textOf(cancellationOf(page))).toMatch(/The app stopped checking on 31 Dec(ember)? 2026.*10:00.*\. Use “Check with LHDN” to find out\./)
  expect(textOf(cancellationOf(page))).not.toContain('goes on checking')
})

test.each(bothKinds)('a %s says that LHDN did not cancel it', async (kind) => {
  const page = await openNote(kind, noteWith(kind, 'valid', accepted, {
    cancellable_until: '2026-12-30T02:00:03Z', cancel_outcome: { type: 'not_cancelled', at: '2026-12-27T02:12:00Z' },
  }))

  expect(textOf(cancellationOf(page))).toMatch(new RegExp(`LHDN did not cancel this ${kind}\\. A check on 27 Dec(ember)? 2026.*10:12.* found that it is still valid\\.`))
  expect(buttonsOf(cancellationOf(page))).toEqual([`Cancel ${kind}`])
})

test.each(bothKinds)('a %s that LHDN does not have is not said to be cancelled there', async (kind) => {
  const page = await openNote(kind, noteWith(kind, 'rejected', reasons))
  await click(page, `Cancel ${kind}`)

  expect(textOf(page.get('dialog'))).not.toContain('LHDN')
})

test.each(bothKinds)('the button asks LHDN for the result of a %s', async (kind) => {
  handlers.check.mockReturnValue({ data: noteWith(kind, 'valid', accepted) })
  const page = await openNote(kind, noteWith(kind, 'submitted', accepted))
  await click(page, 'Check with LHDN')

  await vi.waitFor(() => expect(textOf(lhdnOf(page))).toContain('The status has changed.'))
  expect(textOf(lhdnOf(page))).toContain(`LHDN confirmed that this ${kind} is valid`)
})

test.each(bothKinds)('the page of a new %s refreshes itself until there is a result', async (kind) => {
  useJustIssuedNote().value = noteId
  // The page cannot be mounted while the clock stands still, so the note only arrives after that.
  let load = (_: unknown) => {}
  handlers.show.mockImplementation(() => new Promise(resolve => load = resolve))
  const page = await mountSuspended(kinds[kind].page, { route: kinds[kind].path, attachTo: document.body })
  mounted = page
  await vi.waitFor(() => expect(handlers.show).toHaveBeenCalled())
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
  load({ data: noteWith(kind, 'queued') })
  const settle = async () => {
    for (let turn = 0; turn < 10; turn++) {
      await new Promise(resolve => setImmediate(resolve))
      await flushPromises()
    }
  }
  await settle()
  const news = () => textOf(page.get('h1 + [role="status"]'))
  expect(news()).toBe(`The ${kind} was issued. The app sends it to LHDN, and this page shows the result by itself.`)
  handlers.show.mockReset().mockReturnValue({ data: noteWith(kind, 'valid', accepted) })

  vi.advanceTimersByTime(5_000)
  await settle()
  expect(handlers.show).toHaveBeenCalledTimes(1)
  expect(textOf(lhdnOf(page))).toContain('The status is now Valid.')
  expect(news()).toBe(`The ${kind} was issued.`)

  vi.advanceTimersByTime(60_000)
  await settle()
  expect(handlers.show).toHaveBeenCalledTimes(1)
})

test.each(bothKinds)('the PDF of a %s can be downloaded, and the page says whether it has the QR code', async (kind) => {
  const validationLink = 'https://portal.test/NOTE1/share/LONG2'
  const page = await openNote(kind, noteWith(kind, 'valid', { ...accepted, validation_link: validationLink }))

  expect(page.findAll('a').find(link => link.text() === 'Download PDF')?.attributes('href')).toBe(`/api${kinds[kind].path}/pdf`)
  expect(textOf(page)).toContain('The PDF has LHDN’s QR code.')
})

test.each(bothKinds.flatMap(kind => ([
  [kind, 'queued', true], [kind, 'submitted', true], [kind, 'rejected', false], [kind, 'not_sent', false], [kind, 'cancelled', false],
] as [Kind, string, boolean][])))('the PDF of a %s that is %s is promised a QR code: %s', async (kind, status, isPromised) => {
  const page = await openNote(kind, noteWith(kind, status))

  expect(textOf(page).includes(`The PDF gets LHDN’s QR code once LHDN finds the ${kind} valid. Download it again then.`)).toBe(isPromised)
  expect(textOf(page)).not.toContain('The PDF has LHDN’s QR code.')
})

test.each(bothKinds)('a valid %s without a link says that its PDF has no QR code', async (kind) => {
  const page = await openNote(kind, noteWith(kind, 'valid', accepted))

  expect(textOf(lhdnOf(page))).toContain(`LHDN gave no link to this ${kind}, so the PDF has no QR code.`)
})
