import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { setResponseStatus, type H3Event } from 'h3'
import { beforeEach, expect, test, vi } from 'vitest'
import DefaultLayout from '~/layouts/default.vue'

const respond = vi.fn<(event: H3Event) => unknown>()
registerEndpoint('/api/auth/me', event => respond(event))

const signedIn = {
  data: {
    user: { id: '01k0000000000000000000user', name: 'Demo Owner', email: 'owner@example.test' },
    companies: [{ id: '01k00000000000000000company', name: 'Demo Company' }],
    abilities: ['*'],
  },
}

const mountLayout = () => mountSuspended(DefaultLayout, {
  slots: { default: () => 'Page content' },
})

beforeEach(() => {
  clearNuxtData()
  respond.mockReset()
})

test('renders the top bar, side menu and page content', async () => {
  respond.mockReturnValue(signedIn)

  const layout = await mountLayout()

  expect(layout.get('header').text()).toContain('InvoiceDesk')
  expect(layout.get('nav').text()).toContain('System health')
  expect(layout.get('main').text()).toBe('Page content')
})

test('shows the name of the current user in the top bar', async () => {
  respond.mockReturnValue(signedIn)

  const layout = await mountLayout()

  await vi.waitFor(() => expect(layout.get('header').text()).toContain('Demo Owner'))
  expect(layout.get('header a').attributes('href')).toBe('/logout')
})

test('says nobody is signed in when the API answers 401', async () => {
  respond.mockImplementation((event) => {
    setResponseStatus(event, 401)
    return { message: 'Unauthenticated.' }
  })

  const layout = await mountLayout()

  await vi.waitFor(() => expect(layout.get('header').text()).toContain('Not signed in'))
})

test('says the user could not be loaded when the API fails', async () => {
  respond.mockImplementation((event) => {
    setResponseStatus(event, 500)
    return { message: 'Server Error' }
  })

  const layout = await mountLayout()

  await vi.waitFor(() => expect(layout.get('header').text()).toContain('User unavailable'))
})

test('links to the pages of the current company', async () => {
  respond.mockReturnValue(signedIn)

  const layout = await mountLayout()

  await vi.waitFor(() => expect(layout.get('nav').text()).toContain('Company profile'))
  expect(layout.findAll('nav a').map(link => link.attributes('href'))).toEqual(
    expect.arrayContaining(['/companies/01k00000000000000000company', '/health']),
  )
  expect(layout.get('nav').html()).toContain('/companies/01k00000000000000000company/profile')
  expect(layout.get('nav').html()).toContain('/companies/01k00000000000000000company/tax-rates')
  expect(layout.get('nav').html()).toContain('/companies/01k00000000000000000company/customers')
  expect(layout.get('nav').html()).toContain('/companies/01k00000000000000000company/products')
  expect(layout.get('nav').html()).toContain('/companies/01k00000000000000000company/invoices/new')
  expect(layout.get('nav').html()).toContain('/companies/01k00000000000000000company/invoices"')
})

test('hides the profile link when nobody is signed in', async () => {
  respond.mockImplementation((event) => {
    setResponseStatus(event, 401)
    return { message: 'Unauthenticated.' }
  })

  const layout = await mountLayout()

  await vi.waitFor(() => expect(layout.get('header').text()).toContain('Not signed in'))
  expect(layout.get('nav').text()).not.toContain('Company profile')
})
