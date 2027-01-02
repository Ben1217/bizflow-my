import { mockNuxtImport, mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises } from '@vue/test-utils'
import type { H3Event } from 'h3'
import { beforeEach, expect, test, vi } from 'vitest'
import MonthlyChart from '~/components/MonthlyChart.vue'
import DashboardPage from '~/pages/companies/[company]/index.vue'
import StartPage from '~/pages/index.vue'
import { failWith } from './support'

const { navigate } = vi.hoisted(() => ({ navigate: vi.fn() }))
mockNuxtImport('navigateTo', () => navigate)

const company = '01k00000000000000000company'
const pagePath = `/companies/${company}`
const handlers = {
  dashboard: vi.fn<(event: H3Event) => unknown>(),
  me: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(`/api${pagePath}/dashboard`, event => handlers.dashboard(event))
registerEndpoint('/api/auth/me', event => handlers.me(event))

const nothing = { sales: '0.00', received: '0.00' }
const emptyMonths = ['2026-09', '2026-10', '2026-11', '2026-12', '2027-01', '2027-02'].map(month => ({ month, ...nothing }))
const months = [...emptyMonths.slice(0, 4), { month: '2027-01', sales: '8000.00', received: '1000.00' }, { month: '2027-02', sales: '-2000.00', received: '1234.50' }]
const draft = {
  id: 'draft-1', number: null, status: 'draft', needs_attention: false, customer_name: 'Kedai Maju', issue_date: null, due_date: null,
  total_payable: '50.00', updated_at: '2027-02-10T04:00:00.000000Z',
}
const issued = { ...draft, id: 'issued-1', number: 'INV-000001', status: 'valid', total_payable: '1234.50', payment_status: 'partial' }
const figures = {
  owed: { amount: '13333.60', invoices: 3 },
  overdue: { amount: '1000.00', invoices: 1 },
  months,
  needs_you: { needs_attention: 1, rejected: 0, invalid: 2, draft: 1 },
  refused_notes: { total: 0, latest: [] as unknown[] },
  latest_invoices: [draft, issued],
}
const noTasks = { needs_attention: 0, rejected: 0, invalid: 0, draft: 0 }

const answer = (changes = {}) => handlers.dashboard.mockReturnValue({ data: { ...figures, ...changes } })

async function mountPage() {
  const page = await mountSuspended(DashboardPage, { route: pagePath })
  await vi.waitFor(() => expect(page.text()).not.toContain('Loading'))
  await flushPromises()
  return page
}

beforeEach(() => {
  clearNuxtData()
  navigate.mockReset()
  handlers.dashboard.mockReset()
  handlers.me.mockReset()
  answer()
})

test('shows the four amounts, with this month taken from the last month', async () => {
  const page = await mountPage()

  expect(page.findAll('.tile').map(tile => [tile.get('dt').text(), ...tile.findAll('dd').map(part => part.text())])).toEqual([
    ['Owed to you', 'RM 13,333.60', 'On 3 invoices'],
    ['Overdue', 'RM 1,000.00', 'On 1 invoice'],
    ['Sales this month', 'RM -2,000.00', 'Before tax, with credit and debit notes'],
    ['Received this month', 'RM 1,234.50', 'By payment date'],
  ])
})

test('links each kind of invoice that needs the user to its filtered list, and leaves out the empty kinds', async () => {
  const page = await mountPage()

  expect(page.findAll('.tasks a').map(link => [link.text(), link.attributes('href')])).toEqual([
    ['Needs attention: 1 invoice', `${pagePath}/invoices?status=needs_attention`],
    ['Invalid at LHDN: 2 invoices', `${pagePath}/invoices?status=invalid`],
    ['Not issued yet: 1 invoice', `${pagePath}/invoices?status=draft`],
  ])
})

test('links to each note that LHDN refused, and says how many more there are', async () => {
  answer({
    needs_you: noTasks,
    refused_notes: {
      total: 5,
      latest: [
        { id: 'note-2', type: 'debit_note', number: 'DN-000001', status: 'invalid' },
        { id: 'note-1', type: 'credit_note', number: 'CN-000001', status: 'rejected' },
      ],
    },
  })

  const page = await mountPage()

  expect(page.findAll('.tasks a').map(link => [link.text(), link.attributes('href')])).toEqual([
    ['Debit note DN-000001: invalid at LHDN', `${pagePath}/debit-notes/note-2`],
    ['Credit note CN-000001: rejected by LHDN', `${pagePath}/credit-notes/note-1`],
  ])
  expect(page.get('.tasks').text()).toContain('Refused notes that are not shown here: 3.')
  expect(page.text()).not.toContain('Nothing needs you right now.')
})

test('says so when nothing needs the user', async () => {
  answer({ needs_you: noTasks })

  const page = await mountPage()

  expect(page.text()).toContain('Nothing needs you right now.')
  expect(page.find('.tasks').exists()).toBe(false)
})

test('repeats every amount of the chart in a table', async () => {
  const page = await mountPage()

  const rows = page.findAll('table')[0]!.findAll('tbody tr').map(row => row.findAll('th, td').map(cell => cell.text()))
  expect(rows).toHaveLength(6)
  expect(rows.slice(4)).toEqual([['Jan 2027', '8,000.00', '1,000.00'], ['Feb 2027', '-2,000.00', '1,234.50']])
  expect(page.get('.chart').attributes('aria-hidden')).toBe('true')
})

test('shows a sentence in place of a chart without bars', async () => {
  answer({ months: emptyMonths })

  const page = await mountPage()

  expect(page.text()).toContain('There are no sales or payments in the last 6 months.')
  expect(page.find('.chart').exists()).toBe(false)
})

test('lists the latest invoices with a link to each', async () => {
  const page = await mountPage()

  const rows = page.findAll('table')[1]!.findAll('tbody tr')
  expect(rows.map(row => row.findAll('td').map(cell => cell.text()))).toEqual([
    ['Draft', 'Kedai Maju', 'Draft', '50.00', '–'],
    ['INV-000001', 'Kedai Maju', 'Valid', '1,234.50', 'Partially paid'],
  ])
  expect(rows.map(row => [row.get('a').attributes('aria-label'), row.get('a').attributes('href')])).toEqual([
    ['Open the draft for Kedai Maju', `${pagePath}/invoices/draft-1`],
    ['Open INV-000001', `${pagePath}/invoices/issued-1`],
  ])
})

test('helps a company without invoices to add the first one', async () => {
  answer({ latest_invoices: [], months: emptyMonths, needs_you: noTasks })

  const page = await mountPage()

  expect(page.text()).toContain('There are no invoices yet.')
  expect(page.get('a').attributes('href')).toBe(`${pagePath}/invoices/new`)
  expect(page.find('.tiles').exists()).toBe(false)
  expect(page.find('.chart').exists()).toBe(false)
})

test('can try again after an error', async () => {
  handlers.dashboard.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await mountPage()
  expect(page.get('[role="alert"]').text()).toBe('The dashboard could not be loaded.')

  handlers.dashboard.mockReset()
  answer()
  await page.get('button').trigger('click')

  await vi.waitFor(() => expect(page.text()).toContain('RM 13,333.60'))
})

test('draws bars up from zero, and down from it for a month with more credited than sold', async () => {
  const chart = await mountSuspended(MonthlyChart, { props: { months } })

  // The axis goes from -5,000 to 10,000, so zero is at a third of the height.
  const style = (selector: string, index: number) => {
    const { bottom, height } = chart.findAll<HTMLElement>(`.bar${selector}`)[index]!.element.style
    return [bottom, height].map(size => Math.round(parseFloat(size)))
  }
  expect(chart.findAll('.tick-label').map(label => label.text())).toEqual(['-5K', '0', '5K', '10K'])
  expect(style('.sales', 4)).toEqual([33, 53])
  expect(style('.sales', 5)).toEqual([20, 13])
  expect(style('.received', 4)).toEqual([33, 7])
})

test.each([
  [[], [0]],
  [[0, 0], [0]],
  [[100], [0, 50, 100]],
  [[0.03], [0, 0.01, 0.02, 0.03]],
  [[13900, 1678.4], [0, 5000, 10000, 15000]],
  [[-30, 10], [-30, -20, -10, 0, 10]],
  [[-5], [-6, -4, -2, 0]],
])('the axis for %j has the round numbers %j', (values, ticks) => {
  const result = chartTicks(values)

  expect(result).toHaveLength(ticks.length)
  result.forEach((tick, index) => expect(tick).toBeCloseTo(ticks[index]!, 10))
})

const userIn = (companies: unknown[]) => ({
  data: { user: { id: 'user-1', name: 'Demo Owner', email: 'owner@example.test' }, companies, abilities: ['*'] },
})

test('the start page leads to the dashboard of the company', async () => {
  handlers.me.mockReturnValue(userIn([{ id: company, name: 'Demo Company' }]))

  await mountSuspended(StartPage)

  await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(pagePath, { replace: true }))
})

test('the start page explains why it cannot lead on', async () => {
  handlers.me.mockReturnValue(userIn([]))
  const page = await mountSuspended(StartPage)
  await vi.waitFor(() => expect(page.text()).toContain('You do not belong to a company yet.'))
  page.unmount()

  clearNuxtData()
  handlers.me.mockImplementation(failWith(500, { message: 'Server Error' }))
  const failed = await mountSuspended(StartPage)
  await vi.waitFor(() => expect(failed.get('[role="alert"]').text()).toBe('Your companies could not be loaded.'))
  expect(navigate).not.toHaveBeenCalled()
})
