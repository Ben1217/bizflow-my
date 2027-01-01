import type { TaxRateOption } from './useAllTaxRates'

export interface InvoiceHeader {
  customer_id: string | null
  due_date: string | null
  payment_terms: string | null
  notes: string | null
  round_to_five_sen: boolean
}

/** The fields of a line that the user fills in. Amounts are text, because a JavaScript number can lose decimals. */
export interface InvoiceLineFields {
  product_id: string | null
  description: string | null
  classification_code: string | null
  unit_code: string | null
  quantity: string
  unit_price: string
  discount: string
  tax_rate_id: string | null
}

export interface EditedLine {
  // Stays with the line when others are added or removed, unlike its position.
  key: number
  product_sku: string
  fields: InvoiceLineFields
  // Only while an issued invoice is corrected: the line that it was, and the tax that was saved there.
  saved?: { position: number, tax_name: string | null, tax_type_code: string | null, tax_percentage: string | null }
}

/** How far an issued invoice or note got with LHDN. */
export interface InvoiceSubmission {
  is_connected: boolean
  uuid: string | null
  submitted_at: string | null
  validated_at: string | null
  // The public page at LHDN, only for a valid document.
  validation_link: string | null
  errors: { code: string | null, message: string }[]
  // Why it is not sent yet, or why the result is not known.
  problem: 'login_refused' | 'unavailable' | 'not_found' | 'reasons_missing' | 'cancelled' | 'unexpected' | null
  retry_at: string | null
  // Why the app no longer goes on by itself.
  attention: 'reconciliation' | 'login_refused' | 'unexpected' | 'timed_out' | null
}

/** Whether an issued invoice is cancelled, or can still be. */
export interface InvoiceCancellation {
  // Until when LHDN allows it, only for a valid invoice.
  until: string | null
  is_too_late: boolean
  // Set while LHDN was asked and gave no clear answer.
  requested_at: string | null
  cancelled_at: string | null
  reason: string | null
}

/** What the app found out about the last request to cancel a valid document: LHDN did not do it, or never answered and the app stopped asking. */
export interface CancelOutcome {
  type: 'not_cancelled' | 'cancel_check_stopped'
  at: string
}

/** The seller or the buyer, as they were when the invoice was issued. */
export interface InvoicePartyDetails {
  name: string
  tin: string | null
  // Only the seller has one here.
  registration_number?: string | null
  sst_number: string | null
  phone: string | null
  email: string | null
  address_line_1: string | null
  address_line_2: string | null
  address_line_3: string | null
  postcode: string | null
  city: string | null
  state: string | null
  country_code: string | null
}

/** Money received for an issued invoice. */
export interface InvoicePayment {
  id: string
  amount: string
  paid_on: string
  method: string
  reference: string | null
  // Empty while the payment counts.
  voided_at: string | null
}

/** A credit or debit note, as its invoice lists it. */
export interface ListedNote {
  id: string
  number: string
  status: NoteStatus
  issue_date: string
  total_payable: string
}

/** What can still be credited on a line of a valid invoice, after every credit and debit note that is not cancelled. */
export interface CreditLeft {
  // The position on the invoice.
  line: number
  quantity: string
  taxable: string
  tax: string
}

/** What happened to an issued invoice. */
export interface InvoiceEvent {
  type: 'issued' | 'sent' | 'send_requested' | 'submitted' | 'valid' | 'invalid' | 'rejected' | 'needs_reconciliation'
    | 'corrected' | 'cancel_requested' | 'cancel_not_sent' | 'not_cancelled' | 'cancel_check_stopped' | 'cancelled' | 'payment_recorded' | 'payment_voided'
  at: string
  // The name of the person, or empty when the app did it.
  by: string | null
  // Only for payments.
  amount?: string
  // Only for "sent", where attempts that follow each other are one event.
  attempts?: number
  last_at?: string
}

type InvoiceLineDetails = InvoiceLineFields & LineAmounts & {
  product_sku: string | null
  tax_name: string | null
  tax_type_code: string | null
  tax_percentage: string | null
  tax_exemption_reason: string | null
}

export interface Invoice extends InvoiceHeader, Omit<InvoiceAmounts, 'lines'> {
  id: string
  // Empty until the invoice is issued.
  number: string | null
  status: InvoiceStatus
  version: number
  issue_date: string | null
  customer_name: string | null
  // Only on a draft: what the user should know about the TIN before issuing.
  customer_tin_warning?: string | null
  // Missing on a draft. A cancelled invoice has no payment status.
  seller?: InvoicePartyDetails
  buyer?: InvoicePartyDetails
  payment_status?: PaymentStatus
  amount_paid?: string
  amount_credited?: string
  amount_debited?: string
  balance?: string
  // What was paid too much, after the credit and debit notes.
  refund_due?: string
  payments?: InvoicePayment[]
  credit_notes?: ListedNote[]
  debit_notes?: ListedNote[]
  credit_left?: CreditLeft[]
  lhdn?: InvoiceSubmission
  cancellation?: InvoiceCancellation
  cancel_outcome?: CancelOutcome | null
  timeline?: InvoiceEvent[]
  lines: InvoiceLineDetails[]
}

/** Holds an invoice while it is edited, and saves it. Without an invoice it starts a new one. */
export function useInvoiceForm(initial: Invoice | null, taxRates: TaxRateOption[]) {
  const url = `${useCompanyPaths().api}/invoices`
  const { fieldErrors, requestError, isPending, hasConflict, request } = useRecordRequests('invoice')

  const fields = useInvoiceFields(initial, taxRates, fieldErrors, draftLinesOf)
  const { lines, filledLines, headerBody, preview, sentKeys } = fields

  const body = computed(() => ({ ...headerBody.value, lines: filledLines.value.map(({ fields: line }) => ({ ...line })) }))

  const saved = shallowRef(initial)
  const content = computed(() => JSON.stringify(body.value))
  const savedContent = ref(content.value)
  const isDirty = computed(() => content.value !== savedContent.value)

  // What the server saved counts, until something is changed.
  const savedAmounts = computed(() => isDirty.value ? null : saved.value)
  const totals = computed(() => savedAmounts.value ?? preview.value.totals)

  function lineTotal(line: EditedLine): string | undefined {
    const fromServer = savedAmounts.value?.lines[sentKeys.value.indexOf(line.key)]
    return (fromServer ?? preview.value.lines[lines.value.indexOf(line)])?.total
  }

  async function save(): Promise<Invoice | null> {
    if (isPending.value) {
      return null
    }
    const sent = body.value
    const existing = saved.value
    const keys = fields.currentKeys()

    const response = existing
      ? await request<{ data: Invoice }>(`${url}/${encodeURIComponent(existing.id)}`, 'PUT', { ...sent, version: existing.version })
      : await request<{ data: Invoice }>(url, 'POST', sent)

    sentKeys.value = keys
    if (!response?.body) {
      return null
    }
    saved.value = response.body.data
    savedContent.value = JSON.stringify(sent)
    return response.body.data
  }

  /** Replaces everything in the form with a version from the server. */
  function show(invoice: Invoice) {
    fields.replace(invoice)
    saved.value = invoice
    savedContent.value = content.value
    fieldErrors.value = {}
    requestError.value = ''
    hasConflict.value = false
  }

  return {
    ...fields, saved, content, isDirty, totals, fieldErrors, requestError, isPending, hasConflict, lineTotal, save, show,
  }
}

const draftLinesOf = (invoice: Invoice) =>
  invoice.lines.map(line => ({ product_sku: line.product_sku ?? '', fields: lineFieldsOf(line) }))
