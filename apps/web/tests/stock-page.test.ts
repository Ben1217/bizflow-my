import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises } from '@vue/test-utils'
import { getQuery, readBody, type H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import StockPage from '~/pages/companies/[company]/stock/index.vue'
import { errorBeside, failWith, field, forceClose, isOpen } from './support'

const companyPath = '/companies/01k00000000000000000company'
const pagePath = `${companyPath}/stock`
const cable = {
  id: '01k0000000000000000product',
  sku: 'CBL-001',
  name: 'Network cable',
  unit_code: 'MTR',
  reorder_level: '10.5000',
  stock_level: '38.0000',
  has_stock_history: true,
}
const chair = { ...cable, id: 'chair', sku: 'CHR', name: 'Chair', reorder_level: null, stock_level: '0.0000', has_stock_history: false }

const handlers = {
  list: vi.fn<(event: H3Event) => unknown>(),
  adjust: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(`/api${pagePath}`, { method: 'GET', handler: event => handlers.list(event) })
for (const { id } of [cable, chair]) {
  registerEndpoint(`/api${companyPath}/products/${id}/stock-movements`, {
    method: 'POST', handler: event => handlers.adjust(event),
  })
}

function listOf(data: unknown[], currentPage = 1, lastPage = 1) {
  return { data, meta: { current_page: currentPage, last_page: lastPage, total: data.length } }
}

type Page = Awaited<ReturnType<typeof mountPage>>
let mounted: Page | undefined

async function mountPage(route = pagePath) {
  const wrapper = await mountSuspended(StockPage, { route, attachTo: document.body })
  await vi.waitFor(() => expect(wrapper.text()).not.toContain('Loading'))
  await flushPromises()
  mounted = wrapper
  return wrapper
}

async function openDialog(page: Page, name: string) {
  await page.get(`[aria-label="Adjust stock of ${name}"]`).trigger('click')
  await flushPromises()
}

beforeEach(() => {
  clearNuxtData()
  handlers.list.mockReset().mockReturnValue(listOf([cable, chair]))
  handlers.adjust.mockReset().mockReturnValue({ data: {} })
})

afterEach(() => {
  mounted?.unmount()
  mounted = undefined
})

test('lists the stock without needless zeros', async () => {
  const page = await mountPage()

  const rows = page.findAll('tbody tr').map(row => row.findAll('td').slice(0, 5).map(cell => cell.text()))
  expect(rows).toEqual([
    ['CBL-001', 'Network cable', '38', 'MTR', '10.5'],
    ['CHR', 'Chair', '0', 'MTR', '–'],
  ])
  expect(page.get(`a[href="${companyPath}/products/${cable.id}"]`).text()).toBe('Network cable')
})

test('asks for the page and search in the address', async () => {
  let query: unknown
  handlers.list.mockImplementation((event) => {
    query = getQuery(event)
    return listOf([cable], 2, 3)
  })

  const page = await mountPage(`${pagePath}?page=2&search=cable`)

  expect(query).toEqual({ page: '2', search: 'cable' })
  expect(page.text()).toContain('Page 2 of 3')
})

test.each([
  ['', 'No product tracks stock yet.'],
  ['?search=x', 'No product matches this search.'],
])('says when the list is empty (%s)', async (query, message) => {
  handlers.list.mockReturnValue(listOf([]))

  expect((await mountPage(pagePath + query)).text()).toContain(message)
})

test('offers another try when the list could not be loaded', async () => {
  handlers.list.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await mountPage()
  expect(page.get('[role="alert"]').text()).toContain('could not be loaded')

  handlers.list.mockReset().mockReturnValue(listOf([cable]))
  await page.get('button').trigger('click')

  await vi.waitFor(() => expect(page.text()).toContain('Network cable'))
})

test('saves an adjustment, closes the dialog and reloads the list', async () => {
  let body: unknown
  let path: string | undefined
  handlers.adjust.mockImplementation(async (event) => {
    path = event.path
    body = await readBody(event)
    return { data: {} }
  })
  const page = await mountPage()
  await openDialog(page, 'Network cable')
  expect(page.get('dialog').text()).toContain('Network cable')
  expect(page.get('dialog').text()).toContain('Current level: 38 (unit code MTR)')

  await field(page, 'Reason').setValue('stocktake')
  await field(page, 'Counted quantity').setValue('36.5')
  await field(page, 'Note').setValue('Yearly count')
  handlers.list.mockReturnValue(listOf([{ ...cable, stock_level: '36.5000' }, chair]))
  await page.get('dialog form').trigger('submit')

  await vi.waitFor(() => expect(page.get('tbody tr').text()).toContain('36.5'))
  expect(path).toContain(cable.id)
  expect(body).toEqual({ reason: 'stocktake', quantity: '36.5', note: 'Yearly count' })
  expect(page.find('dialog').exists()).toBe(false)
  expect(page.get('[role="status"]').text()).toBe('The stock of Network cable was changed.')
})

test.each([
  ['receipt', 'Quantity received'],
  ['damage', 'Quantity damaged'],
  ['opening_balance', 'Opening quantity'],
  ['stocktake', 'Counted quantity'],
])('names the quantity for the reason %s', async (reason, label) => {
  const page = await mountPage()
  await openDialog(page, 'Chair')

  await field(page, 'Reason').setValue(reason)

  expect(field(page, label).exists()).toBe(true)
})

test('offers an opening balance only to a product without stock history', async () => {
  const page = await mountPage()
  const reasons = () => page.get('dialog select').findAll('option').map(option => option.text())

  await openDialog(page, 'Chair')
  expect(reasons()).toContain('Opening balance')

  await page.get('dialog button[type="button"]').trigger('click')
  await openDialog(page, 'Network cable')
  expect(reasons()).toEqual(['Choose one', 'Stocktake', 'Damage', 'Receipt'])
})

test('shows a refusal beside its field, and keeps the dialog and the input', async () => {
  const message = 'There is not enough stock. The current level is 38.'
  handlers.adjust.mockImplementation(failWith(422, { message, errors: { quantity: [message] } }))
  const page = await mountPage()
  await openDialog(page, 'Network cable')
  await field(page, 'Reason').setValue('damage')
  await field(page, 'Quantity damaged').setValue('39')

  await page.get('dialog form').trigger('submit')

  await vi.waitFor(() => expect(errorBeside(page, 'Quantity damaged')).toBe(message))
  expect(field(page, 'Quantity damaged').element.value).toBe('39')
  await vi.waitFor(() => expect(document.activeElement).toBe(field(page, 'Quantity damaged').element))
})

/** Saves, and closes the dialog as a second Esc does while the server is still busy. */
async function closeWhileSaving(page: Page, answer: (event: H3Event) => unknown) {
  let finish: () => void = () => {}
  handlers.adjust.mockImplementation(async (event) => {
    await new Promise<void>((resolve) => {
      finish = resolve
    })
    return answer(event)
  })
  await openDialog(page, 'Network cable')
  await field(page, 'Reason').setValue('damage')
  await field(page, 'Quantity damaged').setValue('5')
  await page.get('dialog form').trigger('submit')
  await vi.waitFor(() => expect(handlers.adjust).toHaveBeenCalledOnce())

  await forceClose(page)
  const wasOpen = isOpen(page)
  finish()
  return wasOpen
}

test('the new stock still shows when the browser closes the dialog while it is saved', async () => {
  const page = await mountPage()
  handlers.list.mockReturnValue(listOf([{ ...cable, stock_level: '33.0000' }, chair]))

  const wasOpen = await closeWhileSaving(page, () => ({ data: {} }))

  await vi.waitFor(() => expect(page.get('tbody tr').text()).toContain('33'))
  expect(wasOpen).toBe(true)
  expect(page.get('[role="status"]').text()).toBe('The stock of Network cable was changed.')
  expect(page.find('dialog').exists()).toBe(false)
})

test('a refusal still shows when the browser closes the dialog while it is saved', async () => {
  const page = await mountPage()
  const message = 'There is not enough stock.'

  await closeWhileSaving(page, failWith(422, { message, errors: { quantity: [message] } }))

  await vi.waitFor(() => expect(errorBeside(page, 'Quantity damaged')).toBe(message))
  expect(isOpen(page)).toBe(true)
  expect(field(page, 'Quantity damaged').element.value).toBe('5')
  // Nothing is saved any more, so now it may close.
  await forceClose(page)
  await vi.waitFor(() => expect(page.find('dialog').exists()).toBe(false))
})

test('Cancel closes the dialog without saving, and it opens empty again', async () => {
  const page = await mountPage()
  await openDialog(page, 'Network cable')
  await field(page, 'Reason').setValue('receipt')
  await field(page, 'Quantity received').setValue('5')

  await page.get('dialog button[type="button"]').trigger('click')
  await flushPromises()

  expect(page.find('dialog').exists()).toBe(false)
  expect(handlers.adjust).not.toHaveBeenCalled()
  await openDialog(page, 'Network cable')
  expect(page.get<HTMLInputElement>('#quantity').element.value).toBe('')
})
