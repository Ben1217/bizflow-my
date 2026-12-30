import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import type { H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import InvoicePage from '~/pages/companies/[company]/invoices/[invoice].vue'
import { failWith } from './support'

const companyPath = '/companies/01k00000000000000000company'
const pagePath = `${companyPath}/invoices/01k0000000000000000invoice`
const apiPath = `/api${pagePath}`

const party = {
  name: 'Kedai Maju', tin: 'C2584563200', sst_number: null, phone: '+60123456789', email: null, address_line_1: '12 Jalan Besar',
  address_line_2: null, address_line_3: null, postcode: '50480', city: 'Kuala Lumpur', state: '14', country_code: 'MYS',
}
const waiting = { is_connected: true, uuid: null as string | null, submitted_at: null as string | null, validated_at: null as string | null, errors: [] as unknown[], problem: null as string | null, retry_at: null as string | null, attention: null as string | null, validation_link: null as string | null }

function invoiceWith(status: string, lhdn: Partial<typeof waiting> = {}) {
  return {
    id: '01k0000000000000000invoice', number: 'INV-000001', status, version: 5, customer_id: 'customer-1', customer_name: 'Kedai Maju',
    issue_date: '2026-12-01', due_date: null, payment_terms: null, notes: null, round_to_five_sen: false,
    seller: party, buyer: party, lines: [], tax_subtotals: [],
    total_excluding_tax: '1000.00', total_tax: '80.00', total_including_tax: '1080.00', rounding: '0.00', total_payable: '1080.00',
    payment_status: 'unpaid', amount_paid: '0.00', balance: '1080.00', payments: [], lhdn: { ...waiting, ...lhdn },
  }
}
const submittedWith = (lhdn: Partial<typeof waiting> = {}, status = 'submitted') =>
  invoiceWith(status, { uuid: 'F9D425P6DS7D8IU', submitted_at: '2026-12-27T02:00:00.000000Z', ...lhdn })
const submitted = submittedWith()
const validInvoice = (validatedAt: string | null = '2026-12-27T02:00:03.000000Z') => submittedWith({ validated_at: validatedAt }, 'valid')

const handlers = { show: vi.fn<(event: H3Event) => unknown>(), send: vi.fn<(event: H3Event) => unknown>(), check: vi.fn<(event: H3Event) => unknown>() }
registerEndpoint(apiPath, { method: 'GET', handler: event => handlers.show(event) })
registerEndpoint(`${apiPath}/send`, { method: 'POST', handler: event => handlers.send(event) })
registerEndpoint(`${apiPath}/check`, { method: 'POST', handler: event => handlers.check(event) })
registerEndpoint(`/api${companyPath}/tax-rates`, {
  method: 'GET', handler: () => ({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } }),
})

let mounted: VueWrapper | undefined

async function openPage(invoice: unknown) {
  handlers.show.mockReturnValue({ data: invoice })
  // In the document, because focus only works there.
  mounted = await mountSuspended(InvoicePage, { route: pagePath, attachTo: document.body })
  const page = mounted
  await vi.waitFor(() => expect(page.text()).not.toContain('Loading'))
  await flushPromises()
  return page
}

const section = (page: VueWrapper) => page.get('section[aria-labelledby="lhdn-heading"]')
const buttons = (page: VueWrapper) => section(page).findAll('button')
const names = (page: VueWrapper) => buttons(page).map(item => item.text())

beforeEach(() => {
  clearNuxtData()
  handlers.show.mockReset()
  handlers.send.mockReset()
  handlers.check.mockReset()
})

afterEach(() => {
  mounted?.unmount()
  mounted = undefined
})

test.each([
  [{ retry_at: '2026-12-27T02:01:00.000000Z' }, 'has not said yet whether it is valid. The app asks again by itself at'],
  [{}, 'The app no longer asks by itself.'],
  [{ problem: 'unavailable', retry_at: '2026-12-27T02:01:00.000000Z' }, 'gave no clear answer about whether it is valid. The app asks again by itself at'],
  [{ problem: 'unavailable' }, 'gave no clear answer about whether it is valid. The app no longer asks by itself.'],
  [{ problem: 'reasons_missing', retry_at: '2026-12-27T02:01:00.000000Z' }, 'LHDN says that this invoice is invalid, but the reasons could not be loaded yet.'],
  [{ problem: 'login_refused' }, 'refused the login details'],
  [{ problem: 'cancelled' }, 'was cancelled on the website of LHDN'],
  [{ problem: 'unexpected' }, 'something went wrong in this app'],
])('a submitted invoice with %j says what is known, and cannot be sent again', async (lhdn, text) => {
  const page = await openPage(submittedWith(lhdn))

  expect(page.get('.details').text()).toContain('Submitted')
  expect(section(page).text()).toContain('LHDN document ID: F9D425P6DS7D8IU')
  expect(section(page).text().replace(/\s+/g, ' ')).toContain(text)
  expect(section(page).find('a').exists()).toBe('problem' in lhdn && lhdn.problem === 'login_refused')
  expect(names(page)).toEqual(['Check with LHDN'])
})

test.each([
  ['queued', 'login_refused', 'LHDN refused the login details of this company.'],
  ['needs_reconciliation', 'reconciliation', 'It is not clear whether LHDN has this invoice.'],
  ['queued', 'unexpected', 'Something went wrong in this app.'],
  ['queued', 'timed_out', 'The app no longer tries by itself.'],
  ['submitted', 'timed_out', 'The app no longer tries by itself.'],
])('a %s invoice that needs the user because of %s says why', async (status, attention, text) => {
  const page = await openPage(status === 'submitted' ? submittedWith({ attention }) : invoiceWith(status, { attention }))

  expect(section(page).get('.attention').text().replace(/\s+/g, ' ')).toBe(`Needs attention: ${text}`)
})

test('an invoice that the app goes on with needs no attention', async () => {
  const page = await openPage(invoiceWith('queued'))

  expect(page.text()).not.toContain('Needs attention')
})

test('a submitted invoice of a company without a connection links to the page that makes one', async () => {
  const page = await openPage(submittedWith({ is_connected: false }))

  expect(section(page).get('a').attributes('href')).toBe(`${companyPath}/myinvois`)
  expect(section(page).text()).toContain('so the app cannot ask LHDN')
  expect(names(page)).toEqual([])
})

test.each(['2026-12-27T02:00:03.000000Z', null])('a valid invoice says so, validated at %s', async (validatedAt) => {
  const page = await openPage(validInvoice(validatedAt))

  expect(page.get('.details').text()).toContain('Valid')
  expect(section(page).text()).toContain('LHDN confirmed that this invoice is valid')
  expect(section(page).text()).toContain('LHDN document ID: F9D425P6DS7D8IU')
  expect(section(page).text()).not.toContain('Invalid Date')
  expect(names(page)).toEqual(['Check with LHDN'])
})

test('a valid invoice links to its public page at LHDN, in a new tab that learns nothing about this page', async () => {
  const link = 'https://portal.myinvois.test/F9D425P6DS7D8IU/share/LONG1'
  const page = await openPage(submittedWith({ validation_link: link }, 'valid'))

  const anchor = section(page).get('a')
  expect(anchor.text()).toBe('View on LHDN’s website (opens in a new tab)')
  expect(anchor.attributes()).toMatchObject({ href: link, target: '_blank', rel: 'noopener noreferrer' })
  expect(page.text()).toContain('The PDF has LHDN’s QR code.')
})

test('a valid invoice without a link says so', async () => {
  const page = await openPage(validInvoice())

  expect(section(page).find('a').exists()).toBe(false)
  expect(section(page).text()).toContain('LHDN gave no link to this invoice, so the PDF has no QR code.')
  expect(page.text()).not.toContain('The PDF has LHDN’s QR code.')
})

test.each([
  ['queued', {}, true],
  ['submitted', {}, true],
  ['queued', { is_connected: false }, false],
  ['submitted', { is_connected: false }, false],
  ['submitted', { problem: 'cancelled' }, false],
  ['submitted', { problem: 'reasons_missing' }, false],
  ['submitted', { problem: 'unavailable' }, true],
  ['needs_reconciliation', {}, false],
  ['invalid', {}, false],
  ['rejected', {}, false],
  ['valid', {}, false],
])('%s with %j promises a QR code later: %s', async (status, lhdn, isPromised) => {
  const page = await openPage(submittedWith(lhdn, status))

  expect(page.text().includes('The PDF gets LHDN’s QR code once LHDN finds the invoice valid.')).toBe(isPromised)
})

test('an invalid invoice shows each reason, and cannot be sent again', async () => {
  const page = await openPage(submittedWith({ errors: [{ code: 'CV317', message: 'Wrong state' }, { code: null, message: 'Wrong TIN' }] }, 'invalid'))

  expect(page.get('.details').text()).toContain('Invalid')
  expect(section(page).findAll('li').map(item => item.text().replace(/\s+/g, ' '))).toEqual(['Wrong state (CV317)', 'Wrong TIN'])
  expect(section(page).text()).toContain('LHDN document ID: F9D425P6DS7D8IU')
  expect(names(page)).toEqual([])
})

test('asks LHDN for the result, and shows it', async () => {
  const page = await openPage(submitted)
  handlers.check.mockReturnValue({ data: submitted })
  await buttons(page)[0]!.trigger('click')
  await vi.waitFor(() => expect(section(page).get('[role="status"]').text()).toBe('There is no result yet.'))

  handlers.check.mockReturnValue({ data: validInvoice() })
  await buttons(page)[0]!.trigger('click')

  await vi.waitFor(() => expect(section(page).text()).toContain('LHDN confirmed that this invoice is valid'))
  expect(section(page).get('[role="status"]').text()).toBe('The status has changed.')
  expect(document.activeElement?.id).toBe('lhdn-heading')
  expect(handlers.send).not.toHaveBeenCalled()
})

test('a valid invoice can be checked again, because it may be cancelled at LHDN', async () => {
  const page = await openPage(validInvoice())
  handlers.check.mockReturnValue({ data: validInvoice() })
  await buttons(page)[0]!.trigger('click')
  await vi.waitFor(() => expect(section(page).get('[role="status"]').text()).toBe('LHDN still says that this invoice is valid.'))

  handlers.check.mockReturnValue({ data: submittedWith({}, 'cancelled') })
  await buttons(page)[0]!.trigger('click')

  await vi.waitFor(() => expect(section(page).text()).toContain('This invoice is cancelled'))
  expect(section(page).text()).toContain('LHDN document ID: F9D425P6DS7D8IU')
  expect(names(page)).toEqual([])
})

test('a cancelled invoice that LHDN never had shows no document ID, and cannot be sent', async () => {
  const page = await openPage(invoiceWith('cancelled'))

  expect(section(page).text()).not.toContain('document ID')
  expect(names(page)).toEqual([])
})

test('says why LHDN could not be asked', async () => {
  const page = await openPage(submitted)
  handlers.check.mockImplementation(failWith(409, { message: 'Connect this company to MyInvois first.' }))

  await buttons(page)[0]!.trigger('click')

  await vi.waitFor(() => expect(section(page).get('[role="alert"]').text()).toBe('Connect this company to MyInvois first.'))
  expect(buttons(page)[0]!.attributes('disabled')).toBeUndefined()
})

test('a rejected invoice shows each reason, and can be sent again', async () => {
  const page = await openPage(invoiceWith('rejected', {
    errors: [{ code: 'CF321', message: 'Wrong date' }, { code: null, message: 'LHDN gave no reason.' }],
  }))

  expect(section(page).findAll('li').map(item => item.text().replace(/\s+/g, ' '))).toEqual(['Wrong date (CF321)', 'LHDN gave no reason.'])
  expect(names(page)).toEqual(['Send to LHDN'])
})

test.each([
  [{}, 'has not received this invoice yet', false],
  [{ problem: 'login_refused' }, 'refused the login details', true],
  [{ problem: 'unavailable', retry_at: '2026-12-27T02:01:00.000000Z' }, 'tries again by itself at', false],
  [{ problem: 'unavailable' }, 'stopped trying', false],
  [{ problem: 'unexpected' }, 'something went wrong', false],
])('a queued invoice with %j says why it waits', async (lhdn, text, hasLink) => {
  const page = await openPage(invoiceWith('queued', lhdn))

  expect(section(page).text()).toContain(text)
  expect(section(page).find('a').exists()).toBe(hasLink)
  expect(names(page)).toEqual(['Send to LHDN', 'Check status'])
})

test.each([
  [{ problem: 'unavailable', retry_at: '2026-12-27T02:01:00.000000Z' }, 'looks for it again at'],
  [{ problem: 'unavailable' }, 'could not find out'],
  [{ problem: 'not_found' }, 'LHDN does not have this invoice'],
])('an invoice that requires reconciliation with %j says what is known', async (lhdn, text) => {
  const page = await openPage(invoiceWith('needs_reconciliation', lhdn))

  expect(page.get('.details').text()).toContain('Reconciliation Required')
  expect(section(page).text()).toContain(text)
  expect(section(page).text()).toContain('does not send it again by itself')
  expect(names(page)).toEqual(['Search and send to LHDN', 'Check status'])
})

test('without a connection it links to the page that makes one', async () => {
  const page = await openPage(invoiceWith('queued', { is_connected: false }))

  expect(section(page).get('a').attributes('href')).toBe(`${companyPath}/myinvois`)
  expect(section(page).text()).not.toContain('has not received')
  expect(names(page)).toEqual([])
})

test('sends the invoice, and then checks how far it is', async () => {
  const page = await openPage(invoiceWith('rejected', { errors: [{ code: null, message: 'Wrong date' }] }))
  handlers.send.mockReturnValue({ data: invoiceWith('queued') })

  await buttons(page)[0]!.trigger('click')
  await vi.waitFor(() => expect(section(page).get('[role="status"]').text()).toContain('is being sent'))
  expect(document.activeElement?.id).toBe('lhdn-heading')
  expect(section(page).text()).not.toContain('Wrong date')

  handlers.show.mockReturnValue({ data: submitted })
  await buttons(page)[1]!.trigger('click')
  await vi.waitFor(() => expect(section(page).text()).toContain('F9D425P6DS7D8IU'))
  expect(page.get('.details').text()).toContain('Submitted')
  expect(handlers.send).toHaveBeenCalledTimes(1)
})

test('says why the invoice was not sent', async () => {
  const page = await openPage(invoiceWith('queued'))
  handlers.send.mockImplementation(failWith(409, { message: 'Connect this company to MyInvois first.' }))

  await buttons(page)[0]!.trigger('click')

  await vi.waitFor(() => expect(section(page).get('[role="alert"]').text()).toBe('Connect this company to MyInvois first.'))
  expect(buttons(page)[0]!.attributes('disabled')).toBeUndefined()
})

test('says so when the status could not be loaded', async () => {
  const page = await openPage(invoiceWith('queued'))
  handlers.show.mockImplementation(failWith(500, {}))

  await buttons(page)[1]!.trigger('click')

  await vi.waitFor(() => expect(section(page).get('[role="alert"]').text()).toContain('could not be loaded'))
})

const queueDown = 'The app cannot send this invoice right now. It is saved and waiting. You can also try again now.'

test('when the app cannot send now, the message of the server stays and the invoice is loaded again', async () => {
  const page = await openPage(invoiceWith('rejected', { errors: [{ code: null, message: 'Wrong buyer' }] }))
  handlers.send.mockImplementation(failWith(503, { message: queueDown }))
  handlers.show.mockReturnValue({ data: invoiceWith('queued') })

  await buttons(page)[0]!.trigger('click')
  await vi.waitFor(() => expect(section(page).text()).toContain('LHDN has not received this invoice yet.'))

  expect(section(page).get('[role="alert"]').text()).toBe(queueDown)
  expect(section(page).text()).not.toContain('Wrong buyer')
  expect(document.activeElement?.id).toBe('lhdn-heading')

  handlers.send.mockReset().mockReturnValue({ data: invoiceWith('queued') })
  await buttons(page)[0]!.trigger('click')
  await vi.waitFor(() => expect(section(page).get('[role="status"]').text()).toContain('The invoice is being sent.'))
  expect(section(page).find('[role="alert"]').exists()).toBe(false)
})

test('the message stays when the invoice cannot be loaded again either', async () => {
  const page = await openPage(invoiceWith('queued'))
  handlers.send.mockImplementation(failWith(503, { message: queueDown }))
  handlers.show.mockReset().mockImplementation(failWith(500, {}))

  await buttons(page)[0]!.trigger('click')
  await vi.waitFor(() => expect(handlers.show).toHaveBeenCalled())
  await flushPromises()

  expect(section(page).get('[role="alert"]').text()).toBe(queueDown)
  expect(buttons(page)[0]!.attributes('disabled')).toBeUndefined()
})

test('when the next check cannot be planned, the message of the server stays and the invoice is loaded again', async () => {
  const late = 'LHDN has this invoice, but there is no final result yet. The app asks again by itself, but later than planned.'
  const page = await openPage(submitted)
  handlers.check.mockImplementation(failWith(503, { message: late }))
  handlers.show.mockReturnValue({ data: submittedWith({ retry_at: '2026-12-27T02:10:00.000000Z' }) })

  await buttons(page)[0]!.trigger('click')
  await vi.waitFor(() => expect(section(page).text()).toContain('The app asks again by itself at'))

  expect(section(page).get('[role="alert"]').text()).toBe(late)
  expect(section(page).text()).toContain('LHDN received this invoice on')
  expect(names(page)).toEqual(['Check with LHDN'])
})
