import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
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

async function login(clientId) {
  const response = await requestToken({ ...credentials, client_id: clientId })
  return { Authorization: `Bearer ${(await response.json()).access_token}` }
}

function submissionOf(number, hash) {
  const document = JSON.stringify({ Invoice: [{ ID: [{ _: number }], IssueDate: [{ _: '2026-12-27' }], IssueTime: [{ _: '02:00:00Z' }] }] })
  return JSON.stringify({ documents: [{
    format: 'JSON', document: Buffer.from(document).toString('base64'), codeNumber: number,
    documentHash: hash ?? createHash('sha256').update(document).digest('hex'),
  }] })
}

const submit = (headers, body) => fetch(`${baseUrl}/api/v1.0/documentsubmissions/`, { method: 'POST', headers, body })
const search = (headers, from = '2026-12-27T01:59:59Z', to = '2026-12-27T02:00:01Z') =>
  fetch(`${baseUrl}/api/v1.0/documents/search?issueDateFrom=${from}&issueDateTo=${to}`, { headers })

test('accepts a document once, and finds it by its moment of issue', async () => {
  const headers = await login('shop')
  const response = await submit(headers, submissionOf('INV-000001'))
  const { submissionUid, acceptedDocuments: [accepted], rejectedDocuments } = await response.json()

  assert.equal(response.status, 202)
  assert.equal(accepted.invoiceCodeNumber, 'INV-000001')
  assert.deepEqual(rejectedDocuments, [])
  const { result: [found] } = await (await search(headers)).json()
  assert.equal(found.internalId, 'INV-000001')
  assert.equal(found.uuid, accepted.uuid)
  assert.equal(found.submissionUid, submissionUid)

  const again = await submit(headers, submissionOf('INV-000001'))
  assert.equal(again.status, 422)
  assert.equal((await again.json()).error.errorCode, 'DuplicateSubmission')
  assert.deepEqual((await (await search(headers, '2026-12-27T03:00:00Z', '2026-12-27T03:00:01Z')).json()).result, [])
  assert.deepEqual((await (await search(await login('other-shop'))).json()).result, [])
})

test('rejects a document whose hash is wrong, or for the client that stands for it', async () => {
  for (const [client, hash] of [['shop', 'wrong'], ['reject-all', undefined]]) {
    const body = await (await submit(await login(client), submissionOf('INV-000002', hash))).json()

    assert.deepEqual(body.acceptedDocuments, [])
    assert.equal(body.rejectedDocuments[0].error.innerError[0].errorCode, 'CF321')
  }
})

test('keeps a document whose answer is lost', async () => {
  const headers = await login('lost-answer')

  await assert.rejects(submit(headers, submissionOf('INV-000003')))
  assert.equal((await (await search(headers)).json()).result[0].internalId, 'INV-000003')
})

test('answers mistakes and too many requests', async () => {
  const headers = await login('shop')
  assert.equal((await submit({}, submissionOf('INV-000004'))).status, 401)
  assert.equal((await submit(headers, 'not json')).status, 400)
  assert.equal((await search(headers, '2026-12-27T02:00:00Z', '2026-12-27T02:00:00Z')).status, 400)

  const busy = await submit(await login('too-busy'), submissionOf('INV-000004'))
  assert.equal(busy.status, 429)
  assert.equal(busy.headers.get('Retry-After'), '120')
})
