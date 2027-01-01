import { mockNuxtImport, mountSuspended, registerEndpoint } from '@nuxt/test-utils/runtime'
import { flushPromises } from '@vue/test-utils'
import { readBody, setResponseStatus, type H3Event } from 'h3'
import { beforeEach, expect, test, vi } from 'vitest'
import ForgotPasswordPage from '~/pages/forgot-password.vue'
import LoginPage from '~/pages/login.vue'
import LogoutPage from '~/pages/logout.vue'
import ResetPasswordPage from '~/pages/reset-password.vue'

const { navigateTo } = vi.hoisted(() => ({ navigateTo: vi.fn() }))
mockNuxtImport('navigateTo', () => navigateTo)

const answer = vi.fn<(event: H3Event) => unknown>()
const sent = vi.fn<(path: string, body: unknown) => void>()
for (const path of ['login', 'logout', 'forgot-password', 'reset-password']) {
  registerEndpoint(`/api/auth/${path}`, {
    method: 'POST',
    handler: async (event) => {
      sent(path, path === 'logout' ? undefined : await readBody(event))
      return answer(event)
    },
  })
}

const succeed = (event: H3Event) => {
  setResponseStatus(event, 204)
  return null
}

const failWith = (status: number, body: unknown = {}) => (event: H3Event) => {
  setResponseStatus(event, status)
  return body
}

async function submit(page: Awaited<ReturnType<typeof mountSuspended>>, values: Record<string, string>) {
  for (const [id, value] of Object.entries(values)) {
    await page.get(`#${id}`).setValue(value)
  }
  await page.get('form').trigger('submit')
  await vi.waitFor(() => expect(sent).toHaveBeenCalled())
  await flushPromises()
}

// The router notes here which page of the app the user came from.
const comeFrom = (back: string | null) => vi.spyOn(window.history, 'state', 'get').mockReturnValue({ back })

beforeEach(() => {
  vi.restoreAllMocks()
  answer.mockReset().mockImplementation(succeed)
  sent.mockReset()
  navigateTo.mockReset()
})

test.each([
  ['/login', '/'],
  ['/login?next=/companies/1/invoices?page=2', '/companies/1/invoices?page=2'],
  ['/login?next=https://evil.example', '/'],
  ['/login?next=//evil.example', '/'],
  ['/login?next=/%5Cevil.example', '/'],
])('after a login at %s the user goes to %s', async (route, target) => {
  const page = await mountSuspended(LoginPage, { route })

  await submit(page, { email: 'aminah@example.test', password: 'secret-password' })

  expect(sent).toHaveBeenCalledWith('login', { email: 'aminah@example.test', password: 'secret-password' })
  await vi.waitFor(() => expect(navigateTo).toHaveBeenCalledWith(target, { replace: true }))
})

test('a refused login says why and keeps the email', async () => {
  answer.mockImplementation(failWith(422, { errors: { email: ['The email or the password is not correct.'] } }))
  const page = await mountSuspended(LoginPage, { route: '/login' })

  await submit(page, { email: 'aminah@example.test', password: 'wrong' })

  await vi.waitFor(() => expect(page.text()).toContain('The email or the password is not correct.'))
  expect(page.get<HTMLInputElement>('#email').element.value).toBe('aminah@example.test')
  expect(navigateTo).not.toHaveBeenCalled()
})

test('asking for a link does not say whether the account exists', async () => {
  const page = await mountSuspended(ForgotPasswordPage, { route: '/forgot-password' })

  await submit(page, { email: 'aminah@example.test' })

  await vi.waitFor(() => expect(page.get('[role="status"]').text()).toContain('If aminah@example.test has an account'))
})

test('forgot password shows that emails cannot be sent now', async () => {
  answer.mockImplementation(failWith(503, { message: 'The app cannot send emails right now.' }))
  const page = await mountSuspended(ForgotPasswordPage, { route: '/forgot-password' })

  await submit(page, { email: 'aminah@example.test' })

  await vi.waitFor(() => expect(page.get('[role="alert"]').text()).toBe('The app cannot send emails right now.'))
})

test('sets a new password with the token and the email from the link', async () => {
  const page = await mountSuspended(ResetPasswordPage, { route: '/reset-password#token=abc123&email=a%2Bb%26c%40example.test' })

  await submit(page, { password: 'new-password', password_confirmation: 'new-password' })

  expect(sent).toHaveBeenCalledWith('reset-password', {
    token: 'abc123', email: 'a+b&c@example.test', password: 'new-password', password_confirmation: 'new-password',
  })
  await vi.waitFor(() => expect(page.get('[role="status"]').text()).toContain('Your password is changed'))
})

test('a used link leads to a new one', async () => {
  answer.mockImplementation(failWith(422, { errors: { token: ['This link no longer works. Ask for a new one.'] } }))
  const page = await mountSuspended(ResetPasswordPage, { route: '/reset-password#token=old&email=aminah%40example.test' })

  await submit(page, { password: 'new-password', password_confirmation: 'new-password' })

  await vi.waitFor(() => expect(page.get('[role="alert"]').text()).toBe('This link no longer works. Ask for a new one.'))
  expect(page.get('a').attributes('href')).toBe('/forgot-password')
})

test('a link without a token is refused at once', async () => {
  const page = await mountSuspended(ResetPasswordPage, { route: '/reset-password' })

  expect(page.get('[role="alert"]').text()).toContain('This link is not complete')
  expect(page.find('form').exists()).toBe(false)
})

test.each([['logged in', succeed], ['already logged out', failWith(401)]])('logs out a user who is %s', async (_, response) => {
  answer.mockImplementation(response)
  comeFrom('/')
  await mountSuspended(LogoutPage, { route: '/logout' })

  await vi.waitFor(() => expect(navigateTo).toHaveBeenCalledWith('/login', { external: true, replace: true }))
})

test('a link from another website logs nobody out without a click', async () => {
  comeFrom(null)
  const page = await mountSuspended(LogoutPage, { route: '/logout' })
  await flushPromises()
  expect(sent).not.toHaveBeenCalled()

  await page.get('button').trigger('click')

  await vi.waitFor(() => expect(navigateTo).toHaveBeenCalled())
})

test('says so when the logout failed, and tries again', async () => {
  answer.mockImplementation(failWith(500))
  comeFrom('/')
  const page = await mountSuspended(LogoutPage, { route: '/logout' })
  await vi.waitFor(() => expect(page.get('[role="alert"]').text()).toContain('You are still logged in'))
  expect(navigateTo).not.toHaveBeenCalled()

  answer.mockImplementation(succeed)
  await page.get('button').trigger('click')

  await vi.waitFor(() => expect(navigateTo).toHaveBeenCalled())
})
