import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { after, before, test } from 'node:test'
import { createFakeMyInvois } from './server.mjs'

const VALIDATION_MS = 50
const server = createFakeMyInvois({ validationMs: VALIDATION_MS })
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
  assert.match((await again.json()).error, /^Request payload is identical/)
  assert.deepEqual((await (await search(headers, '2026-12-27T03:00:00Z', '2026-12-27T03:00:01Z')).json()).result, [])
  assert.deepEqual((await (await search(await login('other-shop'))).json()).result, [])
})

test('rejects a document whose hash is wrong, or for the client that stands for it', async () => {
  for (const [client, hash] of [['shop', 'wrong'], ['reject-all', undefined]]) {
    const body = await (await submit(await login(client), submissionOf('INV-000002', hash))).json()

    assert.deepEqual(body.acceptedDocuments, [])
    assert.equal(body.rejectedDocuments[0].error.details[0].code, 'CF321')
  }
})

test('keeps a document whose answer is lost', async () => {
  const headers = await login('lost-answer')

  await assert.rejects(submit(headers, submissionOf('INV-000003')))
  assert.equal((await (await search(headers)).json()).result[0].internalId, 'INV-000003')
})

const read = async (headers, path) => {
  const response = await fetch(`${baseUrl}/api/v1.0${path}`, { headers })
  return { status: response.status, body: await response.json() }
}

async function submitted(client, number) {
  const headers = await login(client)
  const { submissionUid, acceptedDocuments: [{ uuid }] } = await (await submit(headers, submissionOf(number))).json()
  const result = async () => (await read(headers, `/documentsubmissions/${submissionUid}?pageSize=100`)).body
  return { headers, submissionUid, uuid, result }
}

const validated = () => new Promise(resolve => setTimeout(resolve, VALIDATION_MS * 2))

test('a document is in progress first, and then valid', async () => {
  const { uuid, submissionUid, result } = await submitted('slow-shop', 'INV-000005')
  const first = await result()
  await validated()
  const second = await result()

  assert.equal(second.submissionUid, submissionUid)
  assert.equal(second.overallStatus, 'Valid')
  assert.equal(second.documentSummary[0].uuid, uuid)
  assert.equal(second.documentSummary[0].status, 'Valid')
  assert.match(second.documentSummary[0].longId, /^\w+$/)
  assert.match(second.documentSummary[0].dateTimeValidated, /^\d{4}-.*Z$/)
  assert.equal(first.documentSummary[0].longId, null)
})

test('the clients that stand for it get an invalid document with reasons, or never a result', async () => {
  const invalid = await submitted('invalid-all', 'INV-000006')
  const endless = await submitted('never-validated', 'INV-000007')
  await validated()

  assert.equal((await invalid.result()).documentSummary[0].status, 'Invalid')
  assert.equal((await invalid.result()).documentSummary[0].validationResults, undefined)
  const { body } = await read(invalid.headers, `/documents/${invalid.uuid}/details`)
  assert.equal(body.status, 'Invalid')
  const step = body.validationResults.validationSteps.find(({ status }) => status === 'Invalid')
  assert.equal(step.error.innerError[0].errorCode, 'CV317')

  assert.equal((await endless.result()).overallStatus, 'InProgress')
  assert.equal((await endless.result()).documentSummary[0].status, 'Submitted')
})

test('anyone can open the public page of a valid document, and only with its long ID', async () => {
  const { uuid, result } = await submitted('shop', '<b>INV</b>&"1')
  const open = path => fetch(`${baseUrl}${path}`)
  await validated()
  const [{ longId }] = (await result()).documentSummary

  const page = await open(`/${uuid}/share/${longId}`)
  const html = await page.text()
  assert.equal(page.status, 200)
  assert.match(page.headers.get('Content-Type'), /^text\/html/)
  assert.match(html, /fake server/)
  assert.match(html, /&lt;b&gt;INV&lt;\/b&gt;&amp;&quot;1/)
  assert.doesNotMatch(html, /<b>INV/)
  assert.match(html, /Valid/)

  for (const path of [`/${uuid}/share/WRONG`, `/WRONG/share/${longId}`, `/${uuid}/share/null`, `/${uuid}/share`, `/${uuid}`]) {
    assert.equal((await open(path)).status, 404)
  }
})

test('a document that is not valid has no public page', async () => {
  const { uuid, result } = await submitted('invalid-all', 'INV-000011')
  await validated()

  assert.equal((await result()).documentSummary[0].longId, '')
  assert.equal((await fetch(`${baseUrl}/${uuid}/share/null`)).status, 404)
})

test('nobody else can read a document, and an unknown one is not found', async () => {
  const { headers, submissionUid, uuid } = await submitted('shop', 'INV-000008')
  const other = await login('other-shop')

  for (const [who, path] of [
    [other, `/documentsubmissions/${submissionUid}`], [other, `/documents/${uuid}/details`],
    [headers, '/documentsubmissions/UNKNOWN'], [headers, '/documents/UNKNOWN/details'],
  ]) {
    assert.equal((await read(who, path)).status, 404)
  }
  assert.equal((await read({}, `/documents/${uuid}/details`)).status, 401)
})

test('answers mistakes and too many requests', async () => {
  const headers = await login('shop')
  assert.equal((await submit({}, submissionOf('INV-000004'))).status, 401)
  assert.equal((await submit(headers, 'not json')).status, 400)
  assert.equal((await search(headers, '2026-12-27T02:00:00Z', '2026-12-27T02:00:00Z')).status, 400)

  const busy = await submit(await login('too-busy'), submissionOf('INV-000004'))
  assert.equal(busy.status, 429)
  assert.equal(busy.headers.get('Retry-After'), '120')

  const withoutHeader = await submit(await login('too-busy-no-header'), submissionOf('INV-000005'))
  assert.equal(withoutHeader.status, 429)
  assert.equal(withoutHeader.headers.get('Retry-After'), null)
  assert.match((await withoutHeader.json()).message, /120 seconds/)
})

test('checks whether a TIN belongs to an ID', async () => {
  const check = async (tin, query, client = 'any-id') => fetch(`${baseUrl}/api/v1.0/taxpayer/validate/${tin}?${query}`, { headers: await login(client) })
  const id = 'idType=BRN&idValue=201901234567'

  assert.equal((await check('C2584563200', id)).status, 200)
  assert.equal((await check('C4040404040', id)).status, 404)
  assert.equal((await check('C4000000000', id)).status, 400)
  assert.equal((await check('C2584563200', 'idType=OTHER&idValue=1')).status, 400)
  assert.equal((await check('C2584563200', 'idType=BRN')).status, 400)
  assert.equal((await fetch(`${baseUrl}/api/v1.0/taxpayer/validate/C2584563200?${id}`)).status, 401)

  const busy = await check('C2584563200', id, 'too-busy')
  assert.equal(busy.status, 429)
  assert.equal(busy.headers.get('Retry-After'), '120')

  const withoutHeader = await check('C2584563200', id, 'too-busy-no-header')
  assert.equal(withoutHeader.status, 429)
  assert.equal(withoutHeader.headers.get('Retry-After'), null)
  assert.match((await withoutHeader.json()).message, /120 seconds/)
})

const cancel = ({ headers, uuid }, body = { status: 'cancelled', reason: 'Wrong buyer' }, url = baseUrl) => fetch(`${url}/api/v1.0/documents/state/${uuid}/state`, {
  method: 'PUT', headers: { ...headers, 'Content-Type': 'application/json' }, body: JSON.stringify(body),
})

test('cancels a valid document once, and closes its public page', async () => {
  const document = await submitted('shop', 'INV-000020')
  assert.equal((await (await cancel(document)).json()).error.details[0].code, 'IncorrectState')
  await validated()
  const [{ longId }] = (await document.result()).documentSummary

  const response = await cancel(document)
  assert.equal(response.status, 200)
  assert.deepEqual(await response.json(), { uuid: document.uuid, status: 'Cancelled' })

  const [summary] = (await document.result()).documentSummary
  assert.equal(summary.status, 'Cancelled')
  assert.equal(summary.longId, null)
  assert.equal(summary.documentStatusReason, 'Wrong buyer')
  assert.match(summary.cancelDateTime, /^\d{4}-.*Z$/)
  assert.equal((await fetch(`${baseUrl}/${document.uuid}/share/${longId}`)).status, 404)

  const again = await cancel(document)
  assert.equal(again.status, 400)
  assert.equal((await again.json()).error.details[0].code, 'IncorrectState')
})

test('refuses to cancel without a good reason, or for somebody else', async () => {
  const document = await submitted('shop', 'INV-000021')
  await validated()

  for (const body of [{}, { status: 'cancelled' }, { status: 'cancelled', reason: ' ' }, { status: 'cancelled', reason: 'x'.repeat(301) }, { status: 'rejected', reason: 'x' }]) {
    assert.equal((await cancel(document, body)).status, 400)
  }
  assert.equal((await cancel({ ...document, headers: await login('other-shop') })).status, 404)
  assert.equal((await cancel({ ...document, headers: {} })).status, 401)
  assert.equal((await document.result()).documentSummary[0].status, 'Valid')
})

test('the clients that stand for it cannot cancel, or never get the answer', async () => {
  const late = await submitted('cancel-too-late', 'INV-000022')
  const referenced = await submitted('cancel-refused', 'INV-000023')
  const lost = await submitted('cancel-lost-answer', 'INV-000024')
  await validated()

  assert.equal((await (await cancel(late)).json()).error.details[0].code, 'OperationPeriodOver')
  assert.equal((await (await cancel(referenced)).json()).error.details[0].code, 'ActiveReferencingDocuments')
  await assert.rejects(cancel(lost))
  assert.equal((await lost.result()).documentSummary[0].status, 'Cancelled')
})

test('nobody can cancel after the time is over', async (context) => {
  const strict = createFakeMyInvois({ validationMs: 0, cancelWindowMs: -1 })
  await new Promise(resolve => strict.listen(0, '127.0.0.1', resolve))
  context.after(() => strict.close())
  const url = `http://127.0.0.1:${strict.address().port}`
  const headers = await login('shop')
  const response = await fetch(`${url}/api/v1.0/documentsubmissions`, { method: 'POST', headers, body: submissionOf('INV-000025') })
  const { acceptedDocuments: [{ uuid }] } = await response.json()

  assert.equal((await (await cancel({ headers, uuid }, undefined, url)).json()).error.details[0].code, 'OperationPeriodOver')
})

test('rejects a buyer without a city, as the sandbox does', async () => {
  const party = city => [{ Party: [{ PostalAddress: [{ CityName: [{ _: city }] }] }] }]
  const send = async (number, city) => {
    const document = JSON.stringify({ Invoice: [{
      ID: [{ _: number }], IssueDate: [{ _: '2026-12-27' }], IssueTime: [{ _: '02:00:00Z' }], AccountingCustomerParty: party(city),
    }] })
    const response = await fetch(`${baseUrl}/api/v1.0/documentsubmissions/`, {
      method: 'POST',
      headers: await login('shop'),
      body: JSON.stringify({ documents: [{
        format: 'JSON', document: Buffer.from(document).toString('base64'),
        documentHash: createHash('sha256').update(document).digest('hex'), codeNumber: number,
      }] }),
    })
    return response.json()
  }

  assert.equal((await send('INV-000030', '')).rejectedDocuments[0].error.details[0].code, 'CF340')
  assert.equal((await send('INV-000031', 'NA')).acceptedDocuments.length, 1)
})

test('finds an invoice to the general public invalid without the consolidated classification, as the sandbox does', async () => {
  const headers = await login('shop')
  const id = (schemeID, value) => ({ ID: [{ _: value, schemeID }] })
  const send = async (number, ...codes) => {
    const document = JSON.stringify({ Invoice: [{
      ID: [{ _: number }], IssueDate: [{ _: '2026-12-27' }], IssueTime: [{ _: '02:00:00Z' }],
      AccountingCustomerParty: [{ Party: [{
        PartyIdentification: [id('TIN', 'EI00000000010'), id('BRN', 'NA')], PostalAddress: [{ CityName: [{ _: 'NA' }] }],
      }] }],
      InvoiceLine: codes.map(code => ({ Item: [{ CommodityClassification: [{ ItemClassificationCode: [{ _: code }] }] }] })),
    }] })
    const response = await fetch(`${baseUrl}/api/v1.0/documentsubmissions/`, {
      method: 'POST', headers,
      body: JSON.stringify({ documents: [{
        format: 'JSON', document: Buffer.from(document).toString('base64'),
        documentHash: createHash('sha256').update(document).digest('hex'), codeNumber: number,
      }] }),
    })
    return response.json()
  }
  const detailsOf = async (number, ...codes) => {
    const [{ uuid }] = (await send(number, ...codes)).acceptedDocuments
    await new Promise(resolve => setTimeout(resolve, VALIDATION_MS * 2))
    return (await fetch(`${baseUrl}/api/v1.0/documents/${uuid}/details`, { headers })).json()
  }

  const invalid = await detailsOf('INV-000040', '022', '022')
  const codes = invalid.validationResults.validationSteps.flatMap(step => step.error?.innerError.map(error => error.errorCode) ?? [])
  assert.equal(invalid.status, 'Invalid')
  assert.equal(invalid.longId, '')
  assert.deepEqual(codes, ['CV317', 'ERR236'])
  assert.equal((await detailsOf('INV-000041', '004', '004')).status, 'Valid')
  assert.equal((await send('INV-000042', '004', '022')).rejectedDocuments[0].error.details[0].code, 'CF372')
})

test('two buyer TINs pass the TIN check, but their documents are found invalid or rejected until the TIN is corrected', async () => {
  const headers = await login('shop')
  const send = async (tin) => {
    const document = JSON.stringify({ Invoice: [{
      ID: [{ _: 'INV-000050' }], IssueDate: [{ _: '2026-12-27' }], IssueTime: [{ _: '02:00:00Z' }],
      AccountingCustomerParty: [{ Party: [{
        PartyIdentification: [{ ID: [{ _: tin, schemeID: 'TIN' }] }], PostalAddress: [{ CityName: [{ _: 'Ipoh' }] }],
      }] }],
    }] })
    return (await submit(headers, JSON.stringify({ documents: [{
      format: 'JSON', document: Buffer.from(document).toString('base64'), codeNumber: 'INV-000050',
      documentHash: createHash('sha256').update(document).digest('hex'),
    }] }))).json()
  }
  for (const tin of ['C4040404041', 'C4000000001']) {
    const response = await fetch(`${baseUrl}/api/v1.0/taxpayer/validate/${tin}?idType=BRN&idValue=201901234567`, { headers })
    assert.equal(response.status, 200)
  }

  const rejected = await send('C4000000001')
  assert.deepEqual(rejected.acceptedDocuments, [])
  assert.equal(rejected.rejectedDocuments[0].error.details[0].code, 'CF321')

  const { acceptedDocuments: [invalid] } = await send('C4040404041')
  const { acceptedDocuments: [corrected] } = await send('C2584563200')
  await validated()
  const { body } = await read(headers, `/documents/${invalid.uuid}/details`)
  assert.equal(body.status, 'Invalid')
  assert.equal(body.longId, '')
  assert.equal(body.validationResults.validationSteps.find(({ status }) => status === 'Invalid').error.innerError[0].errorCode, 'CV317')
  assert.equal((await read(headers, `/documents/${corrected.uuid}/details`)).body.status, 'Valid')
})

/*
 * Credit and debit notes
 */

const TYPES = { invoice: '01', creditNote: '02', debitNote: '03' }

function documentOf(number, type, originalUuid) {
  const document = JSON.stringify({ Invoice: [{
    ID: [{ _: number }], IssueDate: [{ _: '2026-12-27' }], IssueTime: [{ _: '02:00:00Z' }], InvoiceTypeCode: [{ _: type, listVersionID: '1.0' }],
    ...(originalUuid && { BillingReference: [{ InvoiceDocumentReference: [{ ID: [{ _: 'INV' }], UUID: [{ _: originalUuid }] }] }] }),
    InvoiceLine: [],
  }] })
  return JSON.stringify({ documents: [{
    format: 'JSON', document: Buffer.from(document).toString('base64'), codeNumber: number,
    documentHash: createHash('sha256').update(document).digest('hex'),
  }] })
}

/** Sends a document and waits for its result. */
async function finished(headers, number, type, originalUuid) {
  const { submissionUid, acceptedDocuments: [{ uuid }] } = await (await submit(headers, documentOf(number, type, originalUuid))).json()
  await validated()
  const { documentSummary: [summary] } = await (await fetch(`${baseUrl}/api/v1.0/documentsubmissions/${submissionUid}`, { headers })).json()
  return { uuid, status: summary.status, longId: summary.longId }
}

test('a note is valid only when it refers to a valid invoice of the same taxpayer', async () => {
  const headers = await login('note-shop')
  const invoice = await finished(headers, 'INV-1', TYPES.invoice)
  const elsewhere = await finished(await login('other-note-shop'), 'INV-1', TYPES.invoice)

  const credit = await finished(headers, 'CN-1', TYPES.creditNote, invoice.uuid)
  assert.equal(credit.status, 'Valid')
  assert.equal((await finished(headers, 'DN-1', TYPES.debitNote, invoice.uuid)).status, 'Valid')
  for (const [number, original] of [['CN-2', undefined], ['CN-3', 'UNKNOWN'], ['CN-4', elsewhere.uuid], ['CN-5', credit.uuid]]) {
    const { uuid, status } = await finished(headers, number, TYPES.creditNote, original)

    assert.equal(status, 'Invalid', number)
    const { validationResults } = await (await fetch(`${baseUrl}/api/v1.0/documents/${uuid}/details`, { headers })).json()
    assert.match(JSON.stringify(validationResults), /refer to a valid invoice/)
  }
})

test('a search for one kind of document leaves out the others', async () => {
  const headers = await login('search-shop')
  const invoice = await finished(headers, 'INV-1', TYPES.invoice)
  await finished(headers, 'CN-1', TYPES.creditNote, invoice.uuid)
  const numbersOf = async (type) => {
    const query = `issueDateFrom=2026-12-27T01:59:59Z&issueDateTo=2026-12-27T02:00:01Z${type ? `&documentType=${type}` : ''}`
    const { result } = await (await fetch(`${baseUrl}/api/v1.0/documents/search?${query}`, { headers })).json()
    return result.map(({ internalId }) => internalId)
  }

  assert.deepEqual(await numbersOf(TYPES.invoice), ['INV-1'])
  assert.deepEqual(await numbersOf(TYPES.creditNote), ['CN-1'])
  assert.deepEqual(await numbersOf(TYPES.debitNote), [])
  assert.deepEqual(await numbersOf(), ['INV-1', 'CN-1'])
})

test('an invoice cannot be cancelled before the notes that refer to it', async () => {
  const headers = await login('cancel-note-shop')
  const cancelIt = uuid => fetch(`${baseUrl}/api/v1.0/documents/state/${uuid}/state`, {
    method: 'PUT', headers, body: JSON.stringify({ status: 'cancelled', reason: 'Wrong buyer' }),
  })
  const invoice = await finished(headers, 'INV-1', TYPES.invoice)
  const note = await finished(headers, 'CN-1', TYPES.creditNote, invoice.uuid)
  // An invalid note is not in the way.
  await finished(headers, 'CN-2', TYPES.creditNote, note.uuid)

  const refused = await cancelIt(invoice.uuid)
  assert.equal(refused.status, 400)
  assert.equal((await refused.json()).error.details[0].code, 'ActiveReferencingDocuments')

  assert.equal((await cancelIt(note.uuid)).status, 200)
  assert.equal((await cancelIt(invoice.uuid)).status, 200)
})

test('the public page says which kind of document it is', async () => {
  const headers = await login('page-shop')
  const invoice = await finished(headers, 'INV-1', TYPES.invoice)
  const note = await finished(headers, 'DN-1', TYPES.debitNote, invoice.uuid)

  assert.match(await (await fetch(`${baseUrl}/${invoice.uuid}/share/${invoice.longId}`)).text(), /Invoice INV-1: Valid/)
  assert.match(await (await fetch(`${baseUrl}/${note.uuid}/share/${note.longId}`)).text(), /Debit note DN-1: Valid/)
})
