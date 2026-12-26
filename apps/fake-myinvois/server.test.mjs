import assert from 'node:assert/strict'
import { after, before, test } from 'node:test'
import { createFakeMyInvois } from './server.mjs'

const server = createFakeMyInvois()
const credentials = { client_id: 'any-id', client_secret: 'any-secret', grant_type: 'client_credentials' }
let baseUrl

before(async () => {
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve))
  baseUrl = `http://127.0.0.1:${server.address().port}`
})

after(() => server.close())

const requestToken = fields => fetch(`${baseUrl}/connect/token`, {
  method: 'POST',
  body: new URLSearchParams(fields),
})

test('returns a one-hour bearer token', async () => {
  const response = await requestToken(credentials)
  const body = await response.json()

  assert.equal(response.status, 200)
  assert.match(body.access_token, /^[\w-]+\.[\w-]+\.[\w-]+$/)
  assert.equal(body.token_type, 'Bearer')
  assert.equal(body.expires_in, 3600)
  assert.equal(body.scope, 'InvoicingAPI')
})

for (const field of Object.keys(credentials)) {
  test(`answers 400 invalid_request without ${field}`, async () => {
    const response = await requestToken({ ...credentials, [field]: '' })

    assert.equal(response.status, 400)
    assert.equal((await response.json()).error, 'invalid_request')
  })
}

test('answers 400 for another grant type', async () => {
  const response = await requestToken({ ...credentials, grant_type: 'password' })

  assert.equal(response.status, 400)
  assert.equal((await response.json()).error, 'unsupported_grant_type')
})

test('answers 400 invalid_client for the details that stand for a mistake', async () => {
  for (const mistake of [{ client_id: 'wrong-id' }, { client_secret: 'wrong-secret' }]) {
    const response = await requestToken({ ...credentials, ...mistake })

    assert.equal(response.status, 400)
    assert.equal((await response.json()).error, 'invalid_client')
  }
})

test('answers 503 for the client ID that stands for a server that is down', async () => {
  assert.equal((await requestToken({ ...credentials, client_id: 'server-down' })).status, 503)
})

test('has no other endpoint', async () => {
  assert.equal((await fetch(`${baseUrl}/connect/token`)).status, 404)
  assert.equal((await fetch(`${baseUrl}/api/v1.0/documents`)).status, 404)
})
