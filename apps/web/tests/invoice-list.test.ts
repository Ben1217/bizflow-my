import { mockNuxtImport, mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { getQuery, type H3Event } from 'h3'
import { beforeEach, expect, test, vi } from 'vitest'
import ListPage from '~/pages/companies/[company]/invoices/index.vue'
import { failWith } from './support'

const { navigate } = vi.hoisted(() => ({ navigate: vi.fn() }))
mockNuxtImport('navigateTo', () => navigate)

const pagePath = '/companies/01k00000000000000000company/invoices'
const apiPath = `/api${pagePath}`
const draft = {
  id: 'draft-1', number: null, status: 'draft', customer_name: 'Kedai Maju', issue_date: null, due_date: '2027-01-31',
  total_payable: '1234.50', updated_at: '2026-12-26T16:30:00.000000Z',
}
const issued = {
  ...draft, id: 'issued-1', number: 'INV-000001', status: 'queued', customer_name: 'Kedai Baru', issue_date: '2026-12-26', due_date: null,
  payment_status: 'partial',
}
const nameless = { ...draft, id: 'draft-2', customer_name: null }

const handlers = {
  list: vi.fn<(event: H3Event) => unknown>(),
  duplicate: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(apiPath, { method: 'GET', handler: event => handlers.list(event) })
registerEndpoint(`${apiPath}/draft-1/duplicate`, { method: 'POST', handler: event => handlers.duplicate(event) })

function listOf(data: unknown[], currentPage = 1, lastPage = 1) {
  return { data, meta: { current_page: currentPage, last_page: lastPage, total: data.length } }
}

async function mountPage(query = '') {
  const page = await mountSuspended(ListPage, { route: pagePath + query })
  await vi.waitFor(() => expect(page.text()).not.toContain('Loading'))
  await flushPromises()
  return page
}

const tabs = (page: VueWrapper) => page.get('[aria-label="Status"]').findAll('a')
const duplicateButton = '[aria-label="Duplicate the draft for Kedai Maju"]'

beforeEach(() => {
  clearNuxtData()
  navigate.mockReset()
  handlers.list.mockReset().mockReturnValue(listOf([draft, issued, nameless]))
  handlers.duplicate.mockReset().mockReturnValue({ data: { ...draft, id: 'copy-1' } })
})

test('lists invoices, and shows what is still missing on a draft', async () => {
  const page = await mountPage()

  const rows = page.findAll('tbody tr').map(row => row.findAll('td').slice(0, 8).map(cell => cell.text()))
  expect(rows).toEqual([
    ['–', 'Kedai Maju', 'Draft', '–', '31 Jan 2027', '1,234.50', '–', formatDateTime(draft.updated_at)],
    ['INV-000001', 'Kedai Baru', 'Queued', '26 Dec 2026', '–', '1,234.50', 'Partially paid', formatDateTime(draft.updated_at)],
    ['–', '–', 'Draft', '–', '31 Jan 2027', '1,234.50', '–', formatDateTime(draft.updated_at)],
  ])
  const links = page.findAll('tbody a').map(link => [link.attributes('aria-label'), link.attributes('href')])
  expect(links).toEqual([
    ['Open the draft for Kedai Maju', `${pagePath}/draft-1`],
    ['Open INV-000001', `${pagePath}/issued-1`],
    ['Open the draft without a customer', `${pagePath}/draft-2`],
  ])
})

test('an invoice that needs the user says so beside its status', async () => {
  handlers.list.mockReturnValue(listOf([{ ...issued, needs_attention: true }, { ...issued, id: 'issued-2', needs_attention: false }]))

  const page = await mountPage('?status=needs_attention')

  expect(page.findAll('tbody tr').map(row => row.findAll('td')[2]?.text().replace(/\s+/g, ' '))).toEqual(['Queued Needs attention', 'Queued'])
})

test('the tabs filter by status, keep the search and go back to the first page', async () => {
  let query: unknown
  handlers.list.mockImplementation((event) => {
    query = getQuery(event)
    return listOf([draft], 2, 3)
  })

  const page = await mountPage('?status=draft&search=kedai&page=2')

  expect(query).toEqual({ status: 'draft', search: 'kedai', page: '2' })
  expect(tabs(page).map(tab => [tab.text(), tab.attributes('href'), tab.attributes('aria-current')])).toEqual([
    ['All', `${pagePath}?search=kedai`, 'false'],
    ['Needs attention', `${pagePath}?status=needs_attention&search=kedai`, 'false'],
    ['Draft', `${pagePath}?status=draft&search=kedai`, 'page'],
    ['Queued', `${pagePath}?status=queued&search=kedai`, 'false'],
    ['Reconciliation Required', `${pagePath}?status=needs_reconciliation&search=kedai`, 'false'],
    ['Submitted', `${pagePath}?status=submitted&search=kedai`, 'false'],
    ['Valid', `${pagePath}?status=valid&search=kedai`, 'false'],
    ['Invalid', `${pagePath}?status=invalid&search=kedai`, 'false'],
    ['Rejected', `${pagePath}?status=rejected&search=kedai`, 'false'],
    ['Cancelled', `${pagePath}?status=cancelled&search=kedai`, 'false'],
  ])
  const next = page.get('[aria-label="Pages"]').findAll('a').at(-1)
  expect(next?.attributes('href')).toBe(`${pagePath}?status=draft&search=kedai&page=3`)
})

test('marks "All" when there is no status in the address', async () => {
  const page = await mountPage()

  expect(tabs(page).map(tab => tab.attributes('aria-current'))).toEqual(['page', ...Array(9).fill('false')])
})

test.each([
  ['', 'There are no invoices yet.'],
  ['?status=queued', 'There are no invoices with this status.'],
  ['?status=needs_attention', 'No invoice needs attention.'],
  ['?status=queued&search=nobody', 'No invoice matches this search.'],
])('explains an empty list for "%s"', async (query, message) => {
  handlers.list.mockReturnValue(listOf([]))

  const page = await mountPage(query)

  expect(page.text()).toContain(message)
  expect(tabs(page)).toHaveLength(10)
})

test('offers another try when the list could not be loaded', async () => {
  handlers.list.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await mountPage()
  expect(page.get('[role="alert"]').text()).toContain('The invoices could not be loaded.')

  handlers.list.mockReset().mockReturnValue(listOf([draft]))
  await page.get('section button').trigger('click')

  await vi.waitFor(() => expect(page.text()).toContain('Kedai Maju'))
})

test('Duplicate opens the copy, and a double click makes only one', async () => {
  const page = await mountPage()

  page.get(duplicateButton).trigger('click')
  await page.get(duplicateButton).trigger('click')

  await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(`${pagePath}/copy-1`))
  expect(handlers.duplicate).toHaveBeenCalledOnce()
})

test('says when an invoice could not be copied', async () => {
  handlers.duplicate.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await mountPage()

  await page.get(duplicateButton).trigger('click')

  await vi.waitFor(() => expect(page.get('[role="alert"]').text()).toBe('The copy could not be saved. Try again.'))
  expect(navigate).not.toHaveBeenCalled()
})
