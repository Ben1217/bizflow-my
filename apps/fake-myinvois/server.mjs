// Stands in for LHDN's MyInvois during development. It forgets everything when it stops. Contracts (read 2026-12-27):
// https://sdk.myinvois.hasil.gov.my/api/07-login-as-taxpayer-system/
// https://sdk.myinvois.hasil.gov.my/einvoicingapi/01-validate-taxpayer-tin/
// https://sdk.myinvois.hasil.gov.my/einvoicingapi/02-submit-documents/
// https://sdk.myinvois.hasil.gov.my/einvoicingapi/03-cancel-document/
// https://sdk.myinvois.hasil.gov.my/einvoicingapi/09-search-documents/
// https://sdk.myinvois.hasil.gov.my/einvoicingapi/06-get-submission/
// https://sdk.myinvois.hasil.gov.my/einvoicingapi/08-get-document-details/
// https://sdk.myinvois.hasil.gov.my/faq/ (the link of the QR code)
import { createHash, randomBytes } from 'node:crypto'
import { createServer } from 'node:http'
import { pathToFileURL } from 'node:url'

const PORT = 8000
const TOKEN_LIFETIME_SECONDS = 3600
const DEFAULT_SCOPE = 'InvoicingAPI'
// Any other details are accepted. These stand for mistakes, to try them out.
const WRONG_CLIENT_ID = 'wrong-id'
const WRONG_CLIENT_SECRET = 'wrong-secret'
const CLIENT_ID_WHEN_DOWN = 'server-down'
// These can log in, and then something goes wrong with each new document.
const CLIENT_ID_WHEN_REJECTED = 'reject-all'
const CLIENT_ID_WHEN_BUSY = 'too-busy'
// The same without the Retry-After header, as the real sandbox answered on 2026-12-28.
const CLIENT_ID_WHEN_BUSY_WITHOUT_HEADER = 'too-busy-no-header'
// Keeps the document, but the answer never arrives.
const CLIENT_ID_WHEN_ANSWER_IS_LOST = 'lost-answer'
// These get their documents accepted, and then found invalid or never looked at.
const CLIENT_ID_WHEN_INVALID = 'invalid-all'
const CLIENT_ID_WHEN_NEVER_VALIDATED = 'never-validated'
// These get valid documents, and then something goes wrong when they cancel one.
const CLIENT_ID_WHEN_TOO_LATE = 'cancel-too-late'
const CLIENT_ID_WHEN_REFERENCED = 'cancel-refused'
// Cancels the document, but the answer never arrives.
const CLIENT_ID_WHEN_CANCELLING_IS_LOST = 'cancel-lost-answer'
// Any other TIN belongs to any ID.
const TIN_WITHOUT_MATCH = 'C4040404040'
const TIN_WITH_WRONG_FORMAT = 'C4000000000'
// The TIN check accepts these, and then the document of such a buyer is refused, so that correcting the TIN helps.
const TIN_WHEN_INVALID = 'C4040404041'
const TIN_WHEN_REJECTED = 'C4000000001'
const GENERAL_PUBLIC_TIN = 'EI00000000010'
const CONSOLIDATED = '004'
const INVOICE = '01'
// The app does not send any other types.
const KINDS = { [INVOICE]: 'Invoice', '02': 'Credit note', '03': 'Debit note' }
const ID_TYPES = ['NRIC', 'PASSPORT', 'BRN', 'ARMY']
// Longer than the first check of the app, so that an invoice can be seen while it is submitted.
const VALIDATION_MS = 8000
const CANCEL_WINDOW_MS = 72 * 60 * 60 * 1000
const LONGEST_REASON = 300
const BUSY_SECONDS = 120
const DUPLICATE_WINDOW_MS = 10 * 60 * 1000
const REQUIRED_FIELDS = ['client_id', 'client_secret', 'grant_type']

const encode = value => Buffer.from(JSON.stringify(value)).toString('base64url')

function sendJson(response, status, body) {
  response.writeHead(status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' })
  response.end(JSON.stringify(body))
}

async function readBody(request) {
  return Buffer.concat(await Array.fromAsync(request)).toString()
}

const sendError = (response, status, errorCode, error) =>
  sendJson(response, status, { status: 'Invalid', error: { errorCode, error, innerError: null } })

// Has the shape of a JWT, but the signature is not real.
function createToken(clientId) {
  const issuedAt = Math.floor(Date.now() / 1000)
  const claims = { client_id: clientId, iat: issuedAt, exp: issuedAt + TOKEN_LIFETIME_SECONDS }
  return [encode({ alg: 'none', typ: 'JWT' }), encode(claims), 'fake-signature'].join('.')
}

async function handleToken(request, response) {
  const form = new URLSearchParams(await readBody(request))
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

function clientOf(request) {
  try {
    const claims = request.headers.authorization.match(/^Bearer [\w-]+\.([\w-]+)\./)[1]
    return JSON.parse(Buffer.from(claims, 'base64url')).client_id
  }
  catch {
    // No token, or not one from here, which is all the caller needs to know.
    return undefined
  }
}

const newId = () => randomBytes(13).toString('hex').toUpperCase()

/** Answers the invoice, or null when it does not match what was said about it. */
function readInvoice({ format, document, documentHash, codeNumber }) {
  const bytes = Buffer.from(document ?? '', 'base64')
  if (format !== 'JSON' || createHash('sha256').update(bytes).digest('hex') !== documentHash) {
    return null
  }
  const invoice = JSON.parse(bytes.toString()).Invoice[0]
  return invoice.ID[0]._ === codeNumber ? invoice : null
}

/** Refuses an empty city, as the sandbox does although LHDN's sample of a consolidated invoice has one. */
function cityErrorOf(invoice) {
  const parties = { SUPPLIER: 'AccountingSupplierParty', BUYER: 'AccountingCustomerParty' }
  const found = Object.entries(parties)
    .find(([, party]) => invoice[party]?.[0].Party[0].PostalAddress[0].CityName[0]._ === '')
  return found && { code: 'CF340', message: `City is required. - ${found[0]}` }
}

const classificationsOf = invoice =>
  invoice.InvoiceLine.map(line => line.Item[0].CommodityClassification[0].ItemClassificationCode[0]._)

const typeOf = invoice => invoice.InvoiceTypeCode?.[0]._ ?? INVOICE

/** The LHDN document ID of the invoice that a note is for. */
const originalOf = invoice => invoice.BillingReference?.[0].InvoiceDocumentReference[0].UUID?.[0]._

const buyerIdsOf = invoice =>
  Object.fromEntries((invoice.AccountingCustomerParty?.[0].Party[0].PartyIdentification ?? [])
    .map(({ ID: [{ schemeID, _ }] }) => [schemeID, _]))

function isForGeneralPublic(invoice) {
  const buyer = buyerIdsOf(invoice)
  return buyer.TIN === GENERAL_PUBLIC_TIN && [buyer.BRN, buyer.NRIC].includes('NA')
}

/** LHDN takes a buyer without an ID only when every line has the classification of a consolidated invoice. */
const isWronglyClassified = invoice =>
  isForGeneralPublic(invoice) && classificationsOf(invoice).some(code => code !== CONSOLIDATED)

/** Seen in the sandbox for the general public. Whether it also applies to other buyers was not tested. */
function mixedClassificationErrorOf(invoice) {
  return isForGeneralPublic(invoice) && new Set(classificationsOf(invoice)).size > 1
    ? { code: 'CF372', message: 'All line items should have the same classification code.' }
    : undefined
}

/** Answers a client that is always too busy, and says whether it did. */
function refuseWhenBusy(response, client) {
  if (client === CLIENT_ID_WHEN_BUSY) {
    response.setHeader('Retry-After', BUSY_SECONDS)
    sendError(response, 429, 'TooManyRequests', 'Too many requests')
    return true
  }
  if (client === CLIENT_ID_WHEN_BUSY_WITHOUT_HEADER) {
    // Only known: the seconds are in "message". LHDN's exact words were not saved, so these are invented.
    sendJson(response, 429, { message: `The fake server is busy for ${BUSY_SECONDS} seconds` })
    return true
  }
  return false
}

/** Why a document is not accepted, or undefined when it is. */
function refusalOf(invoice, client) {
  return invoice === null || client === CLIENT_ID_WHEN_REJECTED || buyerIdsOf(invoice).TIN === TIN_WHEN_REJECTED
    ? { code: 'CF321', message: 'The fake server rejects this document on purpose' }
    : cityErrorOf(invoice) ?? mixedClassificationErrorOf(invoice)
}

/** A note must name a valid invoice of the same taxpayer. */
function refersWrongly(invoice, client, store) {
  const original = store.documents.find(item => item.client === client && item.uuid === originalOf(invoice))
  return typeOf(invoice) !== INVOICE
    && !(original?.type === INVOICE && viewOf(original, store.validationMs).status === 'Valid')
}

async function handleSubmission(request, response, client, store) {
  const body = await readBody(request)
  if (refuseWhenBusy(response, client)) return
  const key = `${client} ${body}`
  if (Date.now() - store.bodies.get(key) < DUPLICATE_WINDOW_MS) {
    // A sentence, as in the sandbox, and not the code "DuplicateSubmission" that LHDN documents.
    return sendJson(response, 422, { error: 'Request payload is identical to a previous payload sent in the last 10 Min.' })
  }

  let submitted
  try {
    submitted = JSON.parse(body).documents.map(item => ({ codeNumber: item.codeNumber, invoice: readInvoice(item) }))
  }
  catch {
    return sendError(response, 400, 'BadStructure', 'The submission is not readable')
  }

  const submissionUid = newId()
  const isAccepted = ({ invoice }) => refusalOf(invoice, client) === undefined
  const accepted = submitted.filter(isAccepted).map(({ codeNumber, invoice }) => ({ codeNumber, invoice, uuid: newId() }))
  store.bodies.set(key, Date.now())
  store.documents.push(...accepted.map(({ codeNumber, invoice, uuid }) => ({
    client, uuid, submissionUid, internalId: codeNumber, receivedAt: Date.now(), longId: newId() + newId(),
    dateTimeIssued: `${invoice.IssueDate[0]._}T${invoice.IssueTime[0]._}`,
    type: typeOf(invoice), original: originalOf(invoice), hasWrongReference: refersWrongly(invoice, client, store),
    isMisclassified: isWronglyClassified(invoice), hasInvalidBuyer: buyerIdsOf(invoice).TIN === TIN_WHEN_INVALID,
  })))

  if (client === CLIENT_ID_WHEN_ANSWER_IS_LOST) {
    return response.destroy()
  }
  return sendJson(response, 202, {
    submissionUid: accepted.length ? submissionUid : null,
    acceptedDocuments: accepted.map(({ codeNumber, uuid }) => ({ uuid, invoiceCodeNumber: codeNumber })),
    rejectedDocuments: submitted.filter(item => !isAccepted(item)).map(({ codeNumber, invoice }) => ({
      invoiceCodeNumber: codeNumber,
      // As the sandbox answered on 2026-12-28, which is not the shape that LHDN documents.
      error: {
        code: '2', message: 'Validation Error', target: codeNumber, propertyPath: null,
        details: [{ ...refusalOf(invoice, client), target: null, propertyPath: null, details: null }],
      },
    })),
  })
}

/** What LHDN says about a document now. The reasons of an invalid one are only in its details. */
function viewOf(stored, validationMs) {
  const { client, receivedAt, longId, cancelledAt, cancelReason, isMisclassified, hasInvalidBuyer, hasWrongReference, type, original, ...document } = stored
  const validatedAt = receivedAt + validationMs
  const isDone = client !== CLIENT_ID_WHEN_NEVER_VALIDATED && Date.now() >= validatedAt
  const isInvalid = client === CLIENT_ID_WHEN_INVALID || isMisclassified || hasInvalidBuyer || hasWrongReference
  const result = isInvalid ? 'Invalid' : cancelledAt ? 'Cancelled' : 'Valid'
  const status = isDone ? result : 'Submitted'
  return {
    ...document, status,
    // Empty and not null for an invalid document, as in the sandbox.
    longId: status === 'Valid' ? longId : status === 'Invalid' ? '' : null,
    dateTimeValidated: isDone ? new Date(validatedAt).toISOString() : null,
    cancelDateTime: cancelledAt ?? null,
    documentStatusReason: cancelReason ?? null,
  }
}

function validationResultsOf(status, { isMisclassified, hasWrongReference }) {
  // LHDN has a step for this, but its code and its words were never seen in the sandbox, so these are invented.
  const wrongReference = {
    errorCode: 'Error06', error: 'Referenced Documents Validator',
    innerError: [{ errorCode: 'FAKE1', error: 'The fake server wants a note to refer to a valid invoice of the same taxpayer', innerError: null }],
  }
  const wrongTaxpayer = {
    errorCode: 'Error05', error: 'Step05-Invalid Taxpayer Profile Validator',
    innerError: [{ errorCode: 'ERR236', error: 'Where General TIN (010) and ID Type BRN/NRIC = NA, applicable for Classification Code 004 only', innerError: null }],
  }
  const wrongState = {
    errorCode: 'Error04', error: 'Step04-Invalid Code Field Validator',
    innerError: [{ errorCode: 'CV317', error: isMisclassified ? 'State Code 17 should be used for Consolidated e-Invoice and non-Malaysian address only - Buyer' : 'The fake server finds this document invalid on purpose', innerError: null }],
  }
  return {
    status,
    validationSteps: [
      { name: 'Step03-Core Fields Validator', status: status === 'Submitted' ? status : 'Valid' },
      hasWrongReference
        ? { name: 'Referenced Documents Validator', status, ...(status === 'Invalid' && { error: wrongReference }) }
        : { name: 'Step04-Code Field Validator', status, ...(status === 'Invalid' && { error: wrongState }) },
      ...(status === 'Invalid' && isMisclassified ? [{ name: 'Step05-Taxpayer Profile Validator', status, error: wrongTaxpayer }] : []),
    ],
  }
}

function handleSubmissionResult(submissionUid, response, client, store) {
  const documentSummary = store.documents
    .filter(item => item.client === client && item.submissionUid === submissionUid)
    .map(item => viewOf(item, store.validationMs))
  if (!documentSummary.length) {
    return sendError(response, 404, 'NotFound', 'There is no such submission')
  }
  // The app sends one document at a time, so all of them have the same status here.
  const [{ status }] = documentSummary
  return sendJson(response, 200, {
    submissionUid, documentCount: documentSummary.length, documentSummary,
    // LHDN documents "in progress" and small letters, but the sandbox answers "InProgress", "Valid" and "Invalid".
    overallStatus: status === 'Submitted' ? 'InProgress' : status,
  })
}

function handleDetails(uuid, response, client, store) {
  const found = store.documents.find(item => item.client === client && item.uuid === uuid)
  if (!found) {
    return sendError(response, 404, 'NotFound', 'There is no such document')
  }
  const document = viewOf(found, store.validationMs)
  return sendJson(response, 200, { ...document, validationResults: validationResultsOf(document.status, found) })
}

function reasonIn(body) {
  try {
    const { status, reason } = JSON.parse(body)
    const isReason = typeof reason === 'string' && reason.trim() !== '' && reason.length <= LONGEST_REASON
    return status === 'cancelled' && isReason ? reason : null
  }
  catch {
    // Not readable is as wrong as a missing reason, which is all the caller needs to know.
    return null
  }
}

// As the sandbox answered on 2026-12-28, which is not the shape that LHDN documents.
const refuseToCancel = (response, code, message) => sendJson(response, 400, { error: {
  code: 'ValidationError', message: 'The document cannot be cancelled', target: 'Update Document Status',
  details: [{ code, target: 'Document.UUID', message }],
} })

async function handleCancellation(uuid, request, response, client, store) {
  const reason = reasonIn(await readBody(request))
  const found = store.documents.find(item => item.client === client && item.uuid === uuid)
  if (!found) {
    return sendError(response, 404, 'NotFound', 'There is no such document')
  }
  if (reason === null) {
    return sendError(response, 400, 'BadArgument', 'The status must be cancelled, with a reason of at most 300 characters')
  }
  const { status, dateTimeValidated } = viewOf(found, store.validationMs)
  if (status !== 'Valid') {
    return refuseToCancel(response, 'IncorrectState', `The document is ${status}`)
  }
  if (client === CLIENT_ID_WHEN_TOO_LATE || Date.now() > Date.parse(dateTimeValidated) + store.cancelWindowMs) {
    return refuseToCancel(response, 'OperationPeriodOver', 'The time to cancel is over')
  }
  const isReferenced = store.documents.some(item => item.client === client && item.original === uuid
    && ['Submitted', 'Valid'].includes(viewOf(item, store.validationMs).status))
  if (client === CLIENT_ID_WHEN_REFERENCED || isReferenced) {
    return refuseToCancel(response, 'ActiveReferencingDocuments', 'Cancel the documents that refer to this one first')
  }

  const cancelled = { ...found, cancelledAt: new Date().toISOString(), cancelReason: reason }
  store.documents = store.documents.map(item => item === found ? cancelled : item)
  return client === CLIENT_ID_WHEN_CANCELLING_IS_LOST
    ? response.destroy()
    : sendJson(response, 200, { uuid, status: 'Cancelled' })
}

function handleSearch(url, response, client, store) {
  const from = url.searchParams.get('issueDateFrom')
  const to = url.searchParams.get('issueDateTo')
  const type = url.searchParams.get('documentType')
  if (!from || !to || from >= to) {
    return sendError(response, 400, 'BadArgument', 'issueDateFrom and issueDateTo are required')
  }
  const result = store.documents
    .filter(item => item.client === client && item.dateTimeIssued >= from && item.dateTimeIssued <= to)
    .filter(item => !type || item.type === type)
    .map(item => viewOf(item, store.validationMs))
  return sendJson(response, 200, { result, metadata: { totalPages: 1, totalCount: result.length } })
}

function handleTin(tin, url, response, client) {
  if (refuseWhenBusy(response, client)) return
  if (tin === TIN_WITH_WRONG_FORMAT || !ID_TYPES.includes(url.searchParams.get('idType')) || !url.searchParams.get('idValue')) {
    return sendError(response, 400, 'BadArgument', 'The TIN or the ID has a wrong format')
  }
  if (tin === TIN_WITHOUT_MATCH) {
    return sendError(response, 404, 'NotFound', 'This TIN does not belong to this ID')
  }
  response.writeHead(200)
  return response.end()
}

const HTML_CHARACTERS = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', '\'': '&#39;' }
const escapeHtml = text => String(text).replace(/[&<>"']/g, character => HTML_CHARACTERS[character])

function sendPage(response, status, title, text) {
  response.writeHead(status, {
    'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'Content-Security-Policy': 'default-src \'none\'',
  })
  response.end(`<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>${title}</title></head>
<body><h1>${title}</h1><p>This is the fake server for development, and not LHDN.</p><p>${text}</p></body>
</html>`)
}

/** Anyone may open it without a login, as on the website of LHDN. Only a valid document has a long ID. */
function handlePublicPage([, uuid, longId], response, store) {
  const found = store.documents.find(item => item.uuid === uuid)
  const document = found && viewOf(found, store.validationMs)
  return document?.status === 'Valid' && document.longId === longId
    ? sendPage(response, 200, 'Fake MyInvois document', `${KINDS[found.type] ?? 'Document'} ${escapeHtml(document.internalId)}: ${document.status}`)
    : sendPage(response, 404, 'Document not found', 'It forgets its documents when it restarts.')
}

async function handle(request, response, store) {
  const url = new URL(request.url, 'http://localhost')
  const route = `${request.method} ${url.pathname.replace(/\/$/, '')}`
  if (route === 'POST /connect/token') {
    return handleToken(request, response)
  }
  const publicPage = route.match(/^GET \/(\w+)\/share\/(\w+)$/)
  if (publicPage) {
    return handlePublicPage(publicPage, response, store)
  }
  const submissionUid = route.match(/^GET \/api\/v1\.0\/documentsubmissions\/(\w+)$/)?.[1]
  const detailsOf = route.match(/^GET \/api\/v1\.0\/documents\/(\w+)\/details$/)?.[1]
  const cancelled = route.match(/^PUT \/api\/v1\.0\/documents\/state\/(\w+)\/state$/)?.[1]
  const tin = route.match(/^GET \/api\/v1\.0\/taxpayer\/validate\/(\w+)$/)?.[1]
  const isKnown = ['POST /api/v1.0/documentsubmissions', 'GET /api/v1.0/documents/search'].includes(route)
  if (!isKnown && !submissionUid && !detailsOf && !cancelled && !tin) {
    return sendJson(response, 404, { error: 'not_found' })
  }

  const client = clientOf(request)
  if (!client) {
    return sendError(response, 401, 'Unauthorized', 'A token is required')
  }
  if (tin) {
    return handleTin(tin, url, response, client)
  }
  if (cancelled) {
    return handleCancellation(cancelled, request, response, client, store)
  }
  if (submissionUid) {
    return handleSubmissionResult(submissionUid, response, client, store)
  }
  if (detailsOf) {
    return handleDetails(detailsOf, response, client, store)
  }
  return request.method === 'POST'
    ? handleSubmission(request, response, client, store)
    : handleSearch(url, response, client, store)
}

export function createFakeMyInvois({ validationMs = VALIDATION_MS, cancelWindowMs = CANCEL_WINDOW_MS } = {}) {
  const store = { validationMs, cancelWindowMs, documents: [], bodies: new Map() }

  return createServer((request, response) => {
    handle(request, response, store).catch((error) => {
      console.error(error)
      response.destroy()
    })
  })
}

const isMainModule = import.meta.url === pathToFileURL(process.argv[1] ?? '').href

if (isMainModule) {
  createFakeMyInvois().listen(PORT)
}
