import type { TaxRateOption } from './useAllTaxRates'
import type { EditedLine, Invoice, InvoiceHeader, InvoiceLineFields } from './useInvoiceForm'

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

/**
 * The fields of an invoice while it is edited, and their totals. Drafts and corrections share them.
 *
 * @param fieldErrors what the server said about the lines that were last sent
 * @param linesOf the lines to start with
 */
export function useInvoiceFields(
  initial: Invoice | null,
  taxRates: TaxRateOption[],
  fieldErrors: Ref<FieldErrors>,
  linesOf: (invoice: Invoice) => Omit<EditedLine, 'key'>[],
) {
  let lastKey = 0
  const withKey = (line: Omit<EditedLine, 'key'>): EditedLine => ({ ...line, key: ++lastKey })
  const newLine = () => withKey({ product_sku: '', fields: { ...EMPTY_LINE } })

  const customerName = ref(initial?.customer_name ?? '')
  const header = reactive(headerOf(initial))
  const lines = ref<EditedLine[]>(initial ? linesOf(initial).map(withKey) : [newLine()])

  // A line that nobody touched is only an invitation to type, so it is not part of the invoice.
  const filledLines = computed(() => lines.value.filter(({ fields }) => !isEmpty(fields)))
  const headerBody = computed(() => ({
    ...header,
    // An emptied date field gives "", which is the same as no date.
    due_date: header.due_date || null,
  }))

  // The server knows lines only by their position, so this remembers which lines it was sent.
  const sentKeys = ref(filledLines.value.map(({ key }) => key))
  const currentKeys = () => filledLines.value.map(({ key }) => key)

  const preview = computed(() => previewInvoice(
    lines.value.map(line => ({ ...line.fields, ...taxOf(line, taxRates) })), header.round_to_five_sen,
  ))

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

  /** Replaces everything with a version from the server. */
  function replace(invoice: Invoice) {
    Object.assign(header, headerOf(invoice))
    customerName.value = invoice.customer_name ?? ''
    lines.value = linesOf(invoice).map(withKey)
    sentKeys.value = currentKeys()
  }

  return {
    header, customerName, lines, filledLines, headerBody, preview, sentKeys, currentKeys, lineErrors, addLine, replace,
    canAddLine: computed(() => lines.value.length < MOST_LINES),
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

function taxOf({ fields, saved }: EditedLine, taxRates: TaxRateOption[]) {
  if (saved && fields.tax_rate_id === SAVED_TAX) {
    return { tax_type_code: saved.tax_type_code, percentage: saved.tax_percentage }
  }
  const rate = taxRates.find(({ id }) => id === fields.tax_rate_id)
  return { tax_type_code: rate?.tax_type_code ?? null, percentage: rate?.percentage ?? null }
}

/** The part of a line that the user fills in, without needless zeros. */
export function lineFieldsOf(line: InvoiceLineFields): InvoiceLineFields {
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
