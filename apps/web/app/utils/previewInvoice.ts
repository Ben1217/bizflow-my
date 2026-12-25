import { Decimal } from 'decimal.js'
import { calculateInvoice, type InvoiceAmounts, type InvoiceLine, type LineAmounts } from './calculateInvoice'

export interface InvoicePreview {
  // In the order of the lines, with null for a line that cannot be calculated yet.
  lines: (LineAmounts | null)[]
  totals: InvoiceAmounts | null
}

// The same limits as SaveInvoiceRequest.php. The server checks them again and explains what is wrong.
const QUANTITY_OR_PRICE = /^(?=.*\d)\d{0,11}(\.\d{0,4})?$/
const DISCOUNT = /^(?=.*\d)\d{0,13}(\.\d{0,2})?$/

/** Calculates what it can while the user types. Totals without the unfinished lines would mislead, so they wait. */
export function previewInvoice(lines: InvoiceLine[], roundToFiveSen: boolean): InvoicePreview {
  const amounts = lines.map(previewLine)

  return {
    lines: amounts,
    totals: amounts.includes(null) ? null : calculateInvoice(lines, roundToFiveSen),
  }
}

function previewLine(line: InvoiceLine): LineAmounts | null {
  const isComplete = QUANTITY_OR_PRICE.test(line.quantity)
    && QUANTITY_OR_PRICE.test(line.unit_price)
    && DISCOUNT.test(line.discount)
  if (!isComplete) {
    return null
  }

  const amounts = calculateInvoice([line], false).lines[0]
  return amounts && !new Decimal(amounts.taxable).isNegative() ? amounts : null
}
