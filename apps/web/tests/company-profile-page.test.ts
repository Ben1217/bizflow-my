import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises } from '@vue/test-utils'
import { readBody, setResponseStatus, type H3Event } from 'h3'
import { beforeEach, expect, test, vi } from 'vitest'
import ProfilePage from '~/pages/companies/[company]/profile.vue'

const companyId = '01k00000000000000000company'
const load = vi.fn<(event: H3Event) => unknown>()
const save = vi.fn<(event: H3Event) => unknown>()
registerEndpoint(`/api/companies/${companyId}`, { method: 'GET', handler: event => load(event) })
registerEndpoint(`/api/companies/${companyId}`, { method: 'PUT', handler: event => save(event) })

const company = {
  id: companyId,
  name: 'Example Trading Sdn. Bhd.',
  tin: 'C1234567890',
  registration_type: 'BRN',
  registration_number: '202001012345',
  sst_number: null,
  msic_code: '46900',
  address_line_1: '1 Example Street',
  address_line_2: null,
  address_line_3: null,
  postcode: '50000',
  city: 'Kuala Lumpur',
  state: 'Kuala Lumpur',
  country_code: 'MYS',
  phone: '+60 3-1234 5678',
  email: 'accounts@example.test',
  allow_negative_stock: false,
}

async function mountPage() {
  const page = await mountSuspended(ProfilePage, { route: `/companies/${companyId}/profile` })
  await vi.waitFor(() => expect(page.text()).not.toContain('Loading'))
  await flushPromises()
  return page
}

type Page = Awaited<ReturnType<typeof mountPage>>

function field(page: Page, label: string) {
  const match = page.findAll('label').find(item => item.text() === label)
  if (!match) {
    throw new Error(`No field is labelled "${label}".`)
  }
  return page.get<HTMLInputElement>(`#${match.attributes('for')}`)
}

function failWith(status: number, body: unknown) {
  return (event: H3Event) => {
    setResponseStatus(event, status)
    return body
  }
}

beforeEach(() => {
  clearNuxtData()
  load.mockReset().mockReturnValue({ data: company })
  save.mockReset().mockReturnValue({ data: company })
})

test('shows every profile field with its saved value', async () => {
  const page = await mountPage()

  expect(field(page, 'Allow negative stock').element.checked).toBe(false)
  const values = Object.fromEntries(page.findAll('label')
    .filter(label => label.text() !== 'Allow negative stock')
    .map(label => [label.text(), field(page, label.text()).element.value]))
  expect(values).toEqual({
    'Company name': 'Example Trading Sdn. Bhd.',
    'TIN': 'C1234567890',
    'Registration type': 'BRN',
    'Registration number': '202001012345',
    'SST number': '',
    'MSIC code': '46900',
    'Address line 1': '1 Example Street',
    'Address line 2': '',
    'Address line 3': '',
    'Postcode': '50000',
    'City': 'Kuala Lumpur',
    'State': 'Kuala Lumpur',
    'Country code': 'MYS',
    'Phone': '+60 3-1234 5678',
    'Email': 'accounts@example.test',
  })
})

test('sends the whole profile and says it was saved', async () => {
  let body: unknown
  save.mockImplementation(async (event) => {
    body = await readBody(event)
    return { data: { ...company, city: 'Ipoh' } }
  })
  const page = await mountPage()

  await field(page, 'City').setValue('Ipoh')
  await field(page, 'Allow negative stock').setValue(true)
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(page.get('[role="status"]').text()).toBe('Profile saved.'))
  const { id, ...profile } = company
  expect(id).toBe(companyId)
  expect(body).toEqual({ ...profile, city: 'Ipoh', allow_negative_stock: true })
})

test('a person can choose MyKad as the registration type', async () => {
  let body: unknown
  save.mockImplementation(async (event) => {
    body = await readBody(event)
    return { data: company }
  })
  const page = await mountPage()

  await field(page, 'Registration type').setValue('NRIC')
  await field(page, 'Registration number').setValue('900101015555')
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(body).toMatchObject({ registration_type: 'NRIC', registration_number: '900101015555' }))
})

test('disables the button while saving', async () => {
  let finish = () => {}
  save.mockImplementation(() => new Promise((resolve) => {
    finish = () => resolve({ data: company })
  }))
  const page = await mountPage()

  await page.get('form').trigger('submit')

  expect(page.get('button').attributes('disabled')).toBeDefined()
  await vi.waitFor(() => expect(save).toHaveBeenCalledOnce())
  finish()
  await vi.waitFor(() => expect(page.get('button').attributes('disabled')).toBeUndefined())
})

test('shows a server error beside its field and keeps the input', async () => {
  save.mockImplementation(failWith(422, {
    message: 'The MSIC code must be 5 digits.',
    errors: { msic_code: ['The MSIC code must be 5 digits.'] },
  }))
  const page = await mountPage()

  await field(page, 'MSIC code').setValue('12')
  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(field(page, 'MSIC code').attributes('aria-invalid')).toBe('true'))
  const input = field(page, 'MSIC code')
  expect(page.get(`#${input.attributes('aria-describedby')}`).text()).toBe('The MSIC code must be 5 digits.')
  expect(input.element.value).toBe('12')
  expect(field(page, 'City').attributes('aria-invalid')).toBeUndefined()
})

test('says the profile was not saved when the server fails', async () => {
  save.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await mountPage()

  await page.get('form').trigger('submit')

  await vi.waitFor(() => expect(page.get('[role="alert"]').text()).toContain('could not be saved'))
})

test('says the company was not found when the API answers 404', async () => {
  load.mockImplementation(failWith(404, { message: 'Company not found.' }))

  const page = await mountPage()

  expect(page.text()).toContain('Company not found')
  expect(page.find('form').exists()).toBe(false)
})

test('offers another try when the profile could not be loaded', async () => {
  load.mockImplementation(failWith(500, { message: 'Server Error' }))
  const page = await mountPage()
  expect(page.text()).toContain('could not be loaded')

  load.mockImplementation(() => ({ data: company }))
  await page.get('button').trigger('click')

  await vi.waitFor(() => expect(page.find('form').exists()).toBe(true))
})

test('a company ID in the address cannot point the request at another API address', async () => {
  const request = vi.spyOn(globalThis, 'fetch')

  await mountSuspended(ProfilePage, { route: '/companies/..%2F..%2Fauth%2Fme/profile' })
  await flushPromises()

  const addresses = request.mock.calls.map(([address]) => String(address))
  request.mockRestore()
  expect(addresses).toContain('/api/companies/..%2F..%2Fauth%2Fme')
  expect(addresses).not.toContain('/api/companies/../../auth/me')
})
