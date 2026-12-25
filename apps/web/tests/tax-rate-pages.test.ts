import { mockNuxtImport, mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises } from '@vue/test-utils'
import { getQuery, readBody, type H3Event } from 'h3'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import EditPage from '~/pages/companies/[company]/tax-rates/[taxRate].vue'
import ListPage from '~/pages/companies/[company]/tax-rates/index.vue'
import NewPage from '~/pages/companies/[company]/tax-rates/new.vue'
import { errorBeside, failWith, field } from './support'

const { navigate } = vi.hoisted(() => ({ navigate: vi.fn() }))
mockNuxtImport('navigateTo', () => navigate)

const pagePath = '/companies/01k00000000000000000company/tax-rates'
const apiPath = `/api${pagePath}`
const rate = {
  id: '01k0000000000000000taxrate',
  name: 'Service Tax 8%',
  tax_type_code: '02',
  percentage: '8.00',
  is_exempt: false,
  exemption_reason: null,
}

const handlers = {
  list: vi.fn<(event: H3Event) => unknown>(),
  show: vi.fn<(event: H3Event) => unknown>(),
  create: vi.fn<(event: H3Event) => unknown>(),
  replace: vi.fn<(event: H3Event) => unknown>(),
  remove: vi.fn<(event: H3Event) => unknown>(),
}
registerEndpoint(apiPath, { method: 'GET', handler: event => handlers.list(event) })
registerEndpoint(apiPath, { method: 'POST', handler: event => handlers.create(event) })
registerEndpoint(`${apiPath}/${rate.id}`, { method: 'GET', handler: event => handlers.show(event) })
registerEndpoint(`${apiPath}/${rate.id}`, { method: 'PUT', handler: event => handlers.replace(event) })
registerEndpoint(`${apiPath}/${rate.id}`, { method: 'DELETE', handler: event => handlers.remove(event) })

function listOf(data: unknown[], currentPage = 1, lastPage = 1) {
  return { data, meta: { current_page: currentPage, last_page: lastPage, total: data.length } }
}

async function mountPage(page: typeof ListPage, route: string, options: { attachTo?: HTMLElement } = {}) {
  const wrapper = await mountSuspended(page, { route, ...options })
  await vi.waitFor(() => expect(wrapper.text()).not.toContain('Loading'))
  await flushPromises()
  return wrapper
}

beforeEach(() => {
  clearNuxtData()
  navigate.mockReset()
  Object.values(handlers).forEach(handler => handler.mockReset().mockReturnValue({ data: rate }))
  handlers.list.mockReturnValue(listOf([rate]))
})

afterEach(() => vi.unstubAllGlobals())

test('lists the tax rates with their type, percentage and exemption', async () => {
  handlers.list.mockReturnValue(listOf([
    rate,
    {
      ...rate, id: 'other', name: 'Exempt', tax_type_code: 'E', percentage: '0.00', is_exempt: true,
      exemption_reason: 'Certificate 1',
    },
  ]))

  const page = await mountPage(ListPage, pagePath)

  const rows = page.findAll('tbody tr').map(row => row.findAll('td').slice(0, 4).map(cell => cell.text()))
  expect(rows).toEqual([
    ['Service Tax 8%', 'Service Tax (02)', '8.00%', 'No'],
    ['Exempt', 'Tax exemption (E)', '0.00%', 'Yes: Certificate 1'],
  ])
})

test('asks for the page in the address and links to the next one', async () => {
  handlers.list.mockImplementation(event => listOf([rate], Number(getQuery(event).page), 3))

  const page = await mountPage(ListPage, `${pagePath}?page=2`)

  expect(page.text()).toContain('Page 2 of 3')
  const links = page.get('[aria-label="Pages"]').findAll('a')
  expect(links.map(link => [link.text(), link.attributes('href')])).toEqual([
    ['Previous', `${pagePath}?page=1`],
    ['Next', `${pagePath}?page=3`],
  ])
})

test('says when there are no tax rates', async () => {
  handlers.list.mockReturnValue(listOf([]))

  expect((await mountPage(ListPage, pagePath)).text()).toContain('There are no tax rates yet.')
})

test('offers another try when the list could not be loaded', async () => {
  handlers.list.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await mountPage(ListPage, pagePath)
  expect(page.get('[role="alert"]').text()).toContain('could not be loaded')

  handlers.list.mockReset().mockReturnValue(listOf([rate]))
  await page.get('button').trigger('click')

  await vi.waitFor(() => expect(page.text()).toContain('Service Tax 8%'))
})

test('deletes a tax rate only after confirmation, then reloads the list', async () => {
  const confirm = vi.fn(() => false)
  vi.stubGlobal('confirm', confirm)
  const page = await mountPage(ListPage, pagePath)

  await page.get('[aria-label="Delete Service Tax 8%"]').trigger('click')
  await flushPromises()
  expect(handlers.remove).not.toHaveBeenCalled()

  confirm.mockReturnValue(true)
  handlers.list.mockReturnValue(listOf([]))
  await page.get('[aria-label="Delete Service Tax 8%"]').trigger('click')

  await vi.waitFor(() => expect(page.text()).toContain('There are no tax rates yet.'))
  expect(handlers.remove).toHaveBeenCalledOnce()
})

test('shows why a tax rate that products use cannot be deleted', async () => {
  vi.stubGlobal('confirm', () => true)
  const message = 'Products or invoices still use this tax rate, so it cannot be deleted.'
  handlers.remove.mockImplementation(failWith(409, { message }))
  const page = await mountPage(ListPage, pagePath)

  await page.get('[aria-label="Delete Service Tax 8%"]').trigger('click')

  await vi.waitFor(() => expect(page.get('[role="alert"]').text()).toBe(message))
  expect(page.text()).toContain('Service Tax 8%')
})

test('creates a tax rate and returns to the list', async () => {
  let body: unknown
  handlers.create.mockImplementation(async (event) => {
    body = await readBody(event)
    return { data: rate }
  })
  const page = await mountPage(NewPage, `${pagePath}/new`)

  await field(page, 'Name').setValue('Exempt buyer')
  await field(page, 'Tax type').setValue('E')
  await field(page, 'Percentage').setValue('0')
  await field(page, 'Exempt from tax').setValue(true)
  await field(page, 'Reason for exemption').setValue('Certificate 1')
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(pagePath))
  expect(body).toEqual({
    name: 'Exempt buyer', tax_type_code: 'E', percentage: 0, is_exempt: true, exemption_reason: 'Certificate 1',
  })
})

test('edits a tax rate with the same form, and drops the reason when it is no longer exempt', async () => {
  let body: unknown
  handlers.show.mockReturnValue({
    data: { ...rate, tax_type_code: 'E', is_exempt: true, exemption_reason: 'Old reason' },
  })
  handlers.replace.mockImplementation(async (event) => {
    body = await readBody(event)
    return { data: rate }
  })
  const page = await mountPage(EditPage, `${pagePath}/${rate.id}`)
  expect(field(page, 'Reason for exemption').element.value).toBe('Old reason')

  await field(page, 'Tax type').setValue('02')
  await field(page, 'Exempt from tax').setValue(false)
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(pagePath))
  const { id, ...fields } = rate
  expect(id).toBe(rate.id)
  expect(body).toEqual(fields)
})

test('shows each server error beside its own field and keeps the input', async () => {
  handlers.create.mockImplementation(failWith(422, {
    message: 'Invalid.',
    errors: {
      name: ['The name field is required.'],
      exemption_reason: ['An exempt tax rate needs a reason.'],
    },
  }))
  const page = await mountPage(NewPage, `${pagePath}/new`)
  await field(page, 'Tax type').setValue('E')
  await field(page, 'Percentage').setValue('0')
  await field(page, 'Exempt from tax').setValue(true)
  await field(page, 'Reason for exemption').setValue('Certificate 1')

  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(errorBeside(page, 'Name')).toBe('The name field is required.'))
  expect(errorBeside(page, 'Reason for exemption')).toBe('An exempt tax rate needs a reason.')
  expect(errorBeside(page, 'Percentage')).toBeUndefined()
  expect(errorBeside(page, 'Tax type')).toBeUndefined()
  expect(field(page, 'Percentage').element.value).toBe('0')
  expect(navigate).not.toHaveBeenCalled()
})

test.each([
  {
    rule: 'tax type E needs the exempt flag',
    type: 'E', percentage: '0', isExempt: false, reason: undefined,
    wrongField: 'Exempt from tax', message: 'Tax type E (Tax exemption) must be marked as exempt.',
  },
  {
    rule: 'the exempt flag needs tax type E',
    type: '02', percentage: '0', isExempt: true, reason: 'Certificate 1',
    wrongField: 'Tax type', message: 'An exempt tax rate must use tax type E (Tax exemption).',
  },
  {
    rule: 'an exempt rate needs a reason',
    type: 'E', percentage: '0', isExempt: true, reason: '  ',
    wrongField: 'Reason for exemption', message: 'An exempt tax rate needs a reason.',
  },
  {
    rule: 'an exempt rate is 0%',
    type: 'E', percentage: '8', isExempt: true, reason: 'Certificate 1',
    wrongField: 'Percentage', message: 'An exempt tax rate must be 0%.',
  },
])('checks before sending that $rule', async ({ type, percentage, isExempt, reason, wrongField, message }) => {
  const page = await mountPage(NewPage, `${pagePath}/new`, { attachTo: document.body })
  await field(page, 'Name').setValue('Exempt buyer')
  await field(page, 'Tax type').setValue(type)
  await field(page, 'Percentage').setValue(percentage)
  await field(page, 'Exempt from tax').setValue(isExempt)
  if (reason !== undefined) {
    await field(page, 'Reason for exemption').setValue(reason)
  }

  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(errorBeside(page, wrongField)).toBe(message))
  expect(page.findAll('[aria-invalid="true"]')).toHaveLength(1)
  expect(page.get('[role="alert"]').text()).toBe('The tax rate was not saved. Check the marked fields.')
  await vi.waitFor(() => expect(document.activeElement).toBe(field(page, wrongField).element))
  expect(field(page, 'Percentage').element.value).toBe(percentage)
  expect(handlers.create).not.toHaveBeenCalled()
  page.unmount()
})

test('says a tax rate was not found', async () => {
  handlers.show.mockImplementation(failWith(404, { message: 'Not found.' }))

  const page = await mountPage(EditPage, `${pagePath}/${rate.id}`)

  expect(page.text()).toContain('Tax rate not found.')
  expect(page.find('form').exists()).toBe(false)
})
