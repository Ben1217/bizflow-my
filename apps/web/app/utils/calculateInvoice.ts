import { Decimal } from 'decimal.js'

/**
 * What the user enters on a line. The amounts are text, because a number cannot store most of them exactly.
 * A draft may still lack the tax rate, and then no tax is added.
 */
export interface InvoiceLine {
  quantity: string
  unit_price: string
  discount: string
  tax_type_code: string | null
  percentage: string | null
}

export interface LineAmounts {
  gross: string
  discount: string
  taxable: string
  tax: string
  total: string
}

export interface TaxSubtotal {
  tax_type_code: string
  taxable: string
  tax: string
}

export interface InvoiceAmounts {
  lines: LineAmounts[]
  tax_subtotals: TaxSubtotal[]
  total_excluding_tax: string
  total_tax: string
  total_including_tax: string
  rounding: string
  total_payable: string
}

const DECIMALS = 2
const FIVE_SEN = '0.05'
const FIVE_SEN_IN_ONE_RINGGIT = 20

// The default of 20 digits would silently round very large amounts. ROUND_HALF_UP rounds halves away from zero.
const Money = Decimal.clone({ precision: 60, rounding: Decimal.ROUND_HALF_UP })

/**
 * Previews the amounts while the user types. The server has the final say, with the same rules in CalculateInvoice.php,
 * which also explains them. Both must pass the cases in fixtures/money-vectors.json.
 */
export function calculateInvoice(lines: InvoiceLine[], roundToFiveSen: boolean): InvoiceAmounts {
  const amounts = lines.map(calculateLine)
  const totalExcludingTax = sum(amounts.map(line => line.taxable))
  const totalTax = sum(amounts.map(line => line.tax))
  const totalIncludingTax = totalExcludingTax.plus(totalTax)
  const totalPayable = roundToFiveSen ? toFiveSen(totalIncludingTax) : totalIncludingTax

  return {
    lines: amounts.map(line => ({
      gross: asText(line.gross),
      discount: asText(line.discount),
      taxable: asText(line.taxable),
      tax: asText(line.tax),
      total: asText(line.taxable.plus(line.tax)),
    })),
    tax_subtotals: [...new Set(lines.map(line => line.tax_type_code))].filter(code => code !== null).sort().map((code) => {
      const ofThisType = amounts.filter(line => line.taxTypeCode === code)
      return {
        tax_type_code: code,
        taxable: asText(sum(ofThisType.map(line => line.taxable))),
        tax: asText(sum(ofThisType.map(line => line.tax))),
      }
    }),
    total_excluding_tax: asText(totalExcludingTax),
    total_tax: asText(totalTax),
    total_including_tax: asText(totalIncludingTax),
    rounding: asText(totalPayable.minus(totalIncludingTax)),
    total_payable: asText(totalPayable),
  }
}

function calculateLine(line: InvoiceLine) {
  const gross = new Money(line.quantity).times(line.unit_price).toDecimalPlaces(DECIMALS)
  const discount = new Money(line.discount).toDecimalPlaces(DECIMALS)
  const taxable = gross.minus(discount)
  const percentage = line.tax_type_code === EXEMPT_TAX_TYPE ? '0' : (line.percentage ?? '0')
  const tax = taxable.times(percentage).times('0.01').toDecimalPlaces(DECIMALS)

  return { taxTypeCode: line.tax_type_code, gross, discount, taxable, tax }
}

function sum(amounts: Decimal[]): Decimal {
  return amounts.reduce((total, amount) => total.plus(amount), new Money(0))
}

function toFiveSen(amount: Decimal): Decimal {
  return amount.times(FIVE_SEN_IN_ONE_RINGGIT).toDecimalPlaces(0).times(FIVE_SEN)
}

function asText(amount: Decimal): string {
  return amount.toFixed(DECIMALS)
}
