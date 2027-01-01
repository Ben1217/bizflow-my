import { mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises } from '@vue/test-utils'
import { readBody, setResponseStatus, type H3Event } from 'h3'
import { beforeEach, expect, test, vi } from 'vitest'
import DefaultLayout from '~/layouts/default.vue'

const user = { id: '01k0000000000000000000user', name: 'Aminah', email: 'aminah@example.test' }
const loadUser = vi.fn<(event: H3Event) => unknown>()
const logIn = vi.fn<(event: H3Event) => unknown>()
registerEndpoint('/api/auth/me', event => loadUser(event))
registerEndpoint('/api/auth/login', { method: 'POST', handler: event => logIn(event) })

const refuse = (status: number, body: unknown = {}) => (event: H3Event) => {
  setResponseStatus(event, status)
  return body
}
registerEndpoint('/api/expired', refuse(401))
registerEndpoint('/api/broken', refuse(500))

const mountLayout = (route: string) => mountSuspended(DefaultLayout, {
  route, slots: { default: () => h('input', { id: 'typed' }) },
})

const currentRoute = () => useRouter().currentRoute.value

beforeEach(() => {
  clearNuxtData()
  useSessionExpired().value = false
  loadUser.mockReset().mockReturnValue({ data: { user, companies: [], abilities: ['*'] } })
  logIn.mockReset()
})

test('a visitor who is not logged in goes to the login page, which knows the way back', async () => {
  loadUser.mockImplementation(refuse(401))

  await mountLayout('/?from=email')

  await vi.waitFor(() => expect(currentRoute().path).toBe('/login'))
  expect(currentRoute().query.next).toBe('/?from=email')
  expect(useSessionExpired().value).toBe(false)
})

test('a login that ends while a page is open keeps the page and asks for the password', async () => {
  logIn.mockImplementation(async (event) => {
    const { password } = await readBody(event)
    return password === 'right-password'
      ? refuse(204, null)(event)
      : refuse(422, { errors: { email: ['The email or the password is not correct.'] } })(event)
  })
  const layout = await mountLayout('/')
  await vi.waitFor(() => expect(layout.text()).toContain('Aminah'))
  await layout.get('#typed').setValue('not saved yet')

  await $fetch('/api/expired').catch(() => undefined)
  await flushPromises()

  expect(layout.get('dialog').text()).toContain('aminah@example.test')
  expect(currentRoute().path).toBe('/')

  await layout.get('#expired-password').setValue('wrong-password')
  await layout.get('dialog form').trigger('submit')
  await vi.waitFor(() => expect(layout.get('dialog').text()).toContain('The email or the password is not correct.'))

  await layout.get('#expired-password').setValue('right-password')
  await layout.get('dialog form').trigger('submit')
  await vi.waitFor(() => expect(layout.find('dialog').exists()).toBe(false))
  expect(layout.get<HTMLInputElement>('#typed').element.value).toBe('not saved yet')
})

test('other errors do not ask for a login', async () => {
  const layout = await mountLayout('/')
  await vi.waitFor(() => expect(layout.text()).toContain('Aminah'))

  await $fetch('/api/broken', { retry: false }).catch(() => undefined)
  await flushPromises()

  expect(layout.find('dialog').exists()).toBe(false)
})
