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
}

/** How far an issued invoice got with LHDN. */
export interface InvoiceSubmission {
  is_connected: boolean
  uuid: string | null
  submitted_at: string | null
  validated_at: string | null
  // The public page at LHDN, only for a valid invoice.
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

/** What happened to an issued invoice. */
export interface InvoiceEvent {
  type: 'issued' | 'sent' | 'send_requested' | 'submitted' | 'valid' | 'invalid' | 'rejected' | 'needs_reconciliation'
    | 'cancel_requested' | 'cancelled' | 'payment_recorded' | 'payment_voided'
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
  balance?: string
  payments?: InvoicePayment[]
  lhdn?: InvoiceSubmission
  cancellation?: InvoiceCancellation
  timeline?: InvoiceEvent[]
  lines: InvoiceLineDetails[]
}

const MOST_LINES = 100

const EMPTY_LINE: InvoiceLineFields = {
  product_id: null,
  description: null,
  classification_code: null,
  unit_code: null,
  quantity: '1',
  unit_price: '0.00',
  discount: '0.00',
  tax_rate_id: null,
}

/** Holds an invoice while it is edited, and saves it. Without an invoice it starts a new one. */
export function useInvoiceForm(initial: Invoice | null, taxRates: TaxRateOption[]) {
  const url = `${useCompanyPaths().api}/invoices`
  const { fieldErrors, requestError, isPending, hasConflict, request } = useRecordRequests('invoice')

  let lastKey = 0
  const newLine = (fields = EMPTY_LINE, sku = ''): EditedLine => ({ key: ++lastKey, product_sku: sku, fields: { ...fields } })

  const linesOf = (invoice: Invoice) => invoice.lines.map(line => newLine(fieldsOf(line), line.product_sku ?? ''))

  const customerName = ref(initial?.customer_name ?? '')
  const header = reactive(headerOf(initial))
  const lines = ref(initial ? linesOf(initial) : [newLine()])

  // A line that nobody touched is only an invitation to type, so it is not part of the invoice.
  const filledLines = computed(() => lines.value.filter(({ fields }) => !isEmpty(fields)))
  const body = computed(() => ({
    ...header,
    // An emptied date field gives "", which is the same as no date.
    due_date: header.due_date || null,
    lines: filledLines.value.map(({ fields }) => ({ ...fields })),
  }))

  const saved = shallowRef(initial)
  const content = computed(() => JSON.stringify(body.value))
  const savedContent = ref(content.value)
  // The server knows lines only by their position, so this remembers which lines it was sent.
  const sentKeys = ref(filledLines.value.map(({ key }) => key))
  const isDirty = computed(() => content.value !== savedContent.value)

  const preview = computed(() => previewInvoice(lines.value.map(({ fields }) => {
    const rate = taxRates.find(({ id }) => id === fields.tax_rate_id)
    return { ...fields, tax_type_code: rate?.tax_type_code ?? null, percentage: rate?.percentage ?? null }
  }), header.round_to_five_sen))
  // What the server saved counts, until something is changed.
  const savedAmounts = computed(() => isDirty.value ? null : saved.value)
  const totals = computed(() => savedAmounts.value ?? preview.value.totals)

  function lineTotal(line: EditedLine): string | undefined {
    const fromServer = savedAmounts.value?.lines[sentKeys.value.indexOf(line.key)]
    return (fromServer ?? preview.value.lines[lines.value.indexOf(line)])?.total
  }

  function lineErrors(line: EditedLine): FieldErrors {
    const start = `lines.${sentKeys.value.indexOf(line.key)}.`
    return Object.fromEntries(Object.entries(fieldErrors.value)
      .filter(([name]) => name.startsWith(start))
      .map(([name, messages]) => [name.slice(start.length), messages]))
  }

  function addLine() {
    if (lines.value.length < MOST_LINES) {
      lines.value.push(newLine())
    }
  }

  async function save(): Promise<Invoice | null> {
    if (isPending.value) {
      return null
    }
    const sent = body.value
    const existing = saved.value
    const keys = filledLines.value.map(({ key }) => key)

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
    Object.assign(header, headerOf(invoice))
    customerName.value = invoice.customer_name ?? ''
    lines.value = linesOf(invoice)
    saved.value = invoice
    savedContent.value = content.value
    sentKeys.value = filledLines.value.map(({ key }) => key)
    fieldErrors.value = {}
    requestError.value = ''
    hasConflict.value = false
  }

  return {
    header, customerName, lines, saved, content, isDirty, totals, fieldErrors, requestError, isPending, hasConflict,
    canAddLine: computed(() => lines.value.length < MOST_LINES),
    lineTotal, lineErrors, addLine, save, show,
  }
}

function headerOf(invoice: Invoice | null): InvoiceHeader {
  return {
    customer_id: invoice?.customer_id ?? null,
    due_date: invoice?.due_date ?? null,
    payment_terms: invoice?.payment_terms ?? null,
    notes: invoice?.notes ?? null,
    round_to_five_sen: invoice?.round_to_five_sen ?? false,
  }
}

function fieldsOf(line: InvoiceLineFields): InvoiceLineFields {
  return {
    product_id: line.product_id,
    description: line.description,
    classification_code: line.classification_code,
    unit_code: line.unit_code,
    quantity: formatQuantity(line.quantity),
    unit_price: formatPrice(line.unit_price),
    discount: line.discount,
    tax_rate_id: line.tax_rate_id,
  }
}

// An input that was typed in and emptied again holds "", which is the same as nothing.
function isEmpty(fields: InvoiceLineFields) {
  return Object.entries(EMPTY_LINE).every(([name, value]) => (fields[name as keyof InvoiceLineFields] || null) === value)
}
