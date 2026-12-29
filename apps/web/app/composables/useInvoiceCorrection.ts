import type { TaxRateOption } from './useAllTaxRates'
import type { EditedLine, Invoice } from './useInvoiceForm'

/** Whether the invoice keeps the details that it was issued with, or gets the ones of today. */
export type DetailsChoice = 'saved' | 'current'

export interface CorrectionChange {
  field: string
  before?: string | boolean | null
  after?: string | boolean | null
  // The number of a person, which the server does not send.
  is_hidden?: true
}

interface LineTax { name: string, tax_type_code: string, percentage: string, exemption_reason: string | null }

/** What the server says about a correction before anything is saved. */
export interface CorrectionPreview {
  changes: CorrectionChange[]
  lines: {
    type: 'changed' | 'added' | 'removed'
    // The position after the correction, and the one before.
    line: number | null
    saved_line: number | null
    description: string | null
    total: string
    changes: CorrectionChange[]
  }[]
  is_reordered: boolean
  // What comes back to the stock, or is taken from it when negative.
  stock: { product_id: string, sku: string, change: string }[]
  // Lines that keep a tax which is not the rate of today.
  saved_taxes: { line: number, saved: LineTax | null, today: LineTax | null }[]
  newer_details: { customer: string[], company: string[] }
  // PHP sends an empty list and not an empty object.
  problems: FieldErrors | []
  warnings: { field: string, message: string }[]
}

/** What the user looked at, and nothing that was typed since. */
export interface ReviewedCorrection {
  body: Record<string, unknown>
  key: string
  preview: CorrectionPreview
}

/** Holds a refused invoice while it is corrected. The server saves nothing before the user has seen the review. */
export function useInvoiceCorrection(invoice: Invoice, taxRates: TaxRateOption[]) {
  const url = `${useCompanyPaths().api}/invoices/${encodeURIComponent(invoice.id)}/correction`
  const { fieldErrors, requestError, isPending, hasConflict, request } = useRecordRequests('invoice')
  const fields = useInvoiceFields(invoice, taxRates, fieldErrors, savedLinesOf)

  const customerDetails = ref<DetailsChoice>('saved')
  const companyDetails = ref<DetailsChoice>('saved')
  const isOtherCustomer = computed(() => fields.header.customer_id !== invoice.customer_id)

  const body = computed(() => ({
    ...fields.headerBody.value,
    version: invoice.version,
    // The saved details are of the old customer.
    customer_details: isOtherCustomer.value ? 'current' : customerDetails.value,
    company_details: companyDetails.value,
    lines: fields.filledLines.value.map(lineBody),
  }))
  const initialBody = body.value
  const initialContent = JSON.stringify(initialBody)
  const isDirty = computed(() => JSON.stringify(body.value) !== initialContent)

  // Undefined while it is not known, and null when it could not be loaded.
  const newerDetails = shallowRef<CorrectionPreview['newer_details'] | null>()
  // What stops the correction. Unlike other field errors, these messages say what they are about.
  const problems = ref<string[]>([])

  /** Asks about the invoice as it is, because half-typed fields would be refused. */
  async function compareDetails() {
    try {
      const { data } = await $fetch<{ data: CorrectionPreview }>(`${url}/preview`, { method: 'POST', body: initialBody })
      newerDetails.value = data.newer_details
    }
    catch {
      // The form still works, and says that this part is not known.
      newerDetails.value = null
    }
  }

  function showProblems(errors: FieldErrors) {
    fieldErrors.value = errors
    problems.value = Object.values(errors).flatMap(messages => messages ?? [])
    requestError.value = 'The invoice was not corrected. Complete or correct this first:'
  }

  // The same content must keep its key, so that trying again after a lost answer cannot correct twice. Other content
  // needs another one, or the server would answer with the first correction.
  let keyed = { content: '', key: '' }
  function keyFor(content: string) {
    if (keyed.content !== content) {
      keyed = { content, key: crypto.randomUUID() }
    }
    return keyed.key
  }

  /** Answers null when something has to be corrected first, and then the messages say what. */
  async function review(): Promise<ReviewedCorrection | null> {
    if (isPending.value) {
      return null
    }
    problems.value = []
    const sent = body.value
    const keys = fields.currentKeys()
    const response = await request<{ data: CorrectionPreview }>(`${url}/preview`, 'POST', sent, { action: 'reviewed' })
    fields.sentKeys.value = keys
    if (!response?.body) {
      return null
    }
    const preview = response.body.data
    newerDetails.value = preview.newer_details
    if (Object.keys(preview.problems).length > 0) {
      showProblems(preview.problems as FieldErrors)
      return null
    }
    return { body: sent, key: keyFor(JSON.stringify(sent)), preview }
  }

  return {
    ...fields, url, customerDetails, companyDetails, isOtherCustomer, isDirty, newerDetails, problems,
    fieldErrors, requestError, isPending, hasConflict, compareDetails, showProblems, review,
  }
}

const savedLinesOf = (invoice: Invoice): Omit<EditedLine, 'key'>[] => invoice.lines.map((line, index) => ({
  product_sku: line.product_sku ?? '',
  fields: { ...lineFieldsOf(line), tax_rate_id: line.tax_name === null ? null : SAVED_TAX },
  saved: {
    position: index + 1,
    tax_name: line.tax_name,
    tax_type_code: line.tax_type_code,
    tax_percentage: line.tax_percentage,
  },
}))

function lineBody({ fields, saved }: EditedLine) {
  const keepsSavedTax = saved !== undefined && fields.tax_rate_id === SAVED_TAX
  return {
    ...fields,
    tax_rate_id: keepsSavedTax ? null : fields.tax_rate_id,
    saved_line: saved?.position ?? null,
    keeps_saved_tax: keepsSavedTax,
  }
}
