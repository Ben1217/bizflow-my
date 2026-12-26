// Stands in for LHDN's MyInvois during development. Only the token call exists; the rest comes in M3.
// Contract: https://sdk.myinvois.hasil.gov.my/api/07-login-as-taxpayer-system/ (read 2026-12-24)
import { createServer } from 'node:http'
import { pathToFileURL } from 'node:url'

const PORT = 8000
const TOKEN_LIFETIME_SECONDS = 3600
const DEFAULT_SCOPE = 'InvoicingAPI'
// Any other details are accepted. These stand for mistakes, to try them out.
const WRONG_CLIENT_ID = 'wrong-id'
const WRONG_CLIENT_SECRET = 'wrong-secret'
const CLIENT_ID_WHEN_DOWN = 'server-down'
const REQUIRED_FIELDS = ['client_id', 'client_secret', 'grant_type']

const encode = value => Buffer.from(JSON.stringify(value)).toString('base64url')

function sendJson(response, status, body) {
  response.writeHead(status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' })
  response.end(JSON.stringify(body))
}

async function readForm(request) {
  const chunks = await Array.fromAsync(request)
  return new URLSearchParams(Buffer.concat(chunks).toString())
}

// Has the shape of a JWT, but the signature is not real.
function createToken(clientId) {
  const issuedAt = Math.floor(Date.now() / 1000)
  const claims = { client_id: clientId, iat: issuedAt, exp: issuedAt + TOKEN_LIFETIME_SECONDS }
  return [encode({ alg: 'none', typ: 'JWT' }), encode(claims), 'fake-signature'].join('.')
}

async function handleToken(request, response) {
  const form = await readForm(request)
  const missingField = REQUIRED_FIELDS.find(field => !form.get(field))

  if (missingField) {
    return sendJson(response, 400, { error: 'invalid_request', error_description: `${missingField} is required` })
  }
  if (form.get('grant_type') !== 'client_credentials') {
    return sendJson(response, 400, { error: 'unsupported_grant_type' })
  }
  if (form.get('client_id') === CLIENT_ID_WHEN_DOWN) {
    return sendJson(response, 503, { error: 'service_unavailable' })
  }
  if (form.get('client_id') === WRONG_CLIENT_ID || form.get('client_secret') === WRONG_CLIENT_SECRET) {
    return sendJson(response, 400, { error: 'invalid_client' })
  }

  return sendJson(response, 200, {
    access_token: createToken(form.get('client_id')),
    token_type: 'Bearer',
    expires_in: TOKEN_LIFETIME_SECONDS,
    scope: form.get('scope') || DEFAULT_SCOPE,
  })
}

export function createFakeMyInvois() {
  return createServer((request, response) => {
    if (request.method !== 'POST' || request.url !== '/connect/token') {
      return sendJson(response, 404, { error: 'not_found' })
    }

    return handleToken(request, response).catch((error) => {
      console.error(error)
      response.destroy()
    })
  })
}

const isMainModule = import.meta.url === pathToFileURL(process.argv[1] ?? '').href

if (isMainModule) {
  createFakeMyInvois().listen(PORT)
}
