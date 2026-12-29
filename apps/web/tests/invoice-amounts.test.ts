import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { expect, test } from 'vitest'
import { calculateInvoice, type InvoiceAmounts, type InvoiceLine } from '~/utils/calculateInvoice'

interface MoneyVector {
  name: string
  round_to_five_sen: boolean
  lines: InvoiceLine[]
  expected: InvoiceAmounts
}

const FEWEST_MONEY_VECTORS = 30

// The backend reads the same file, see apps/api/tests/Unit/CalculateInvoiceTest.php.
const vectors: MoneyVector[] = JSON.parse(
  readFileSync(resolve(process.cwd(), '../../fixtures/money-vectors.json'), 'utf8'),
)

test.each(vectors)('calculates the shared case: $name', ({ lines, round_to_five_sen, expected }) => {
  expect(calculateInvoice(lines, round_to_five_sen)).toEqual(expected)
})

// Only the calculation: the server takes at most 100 lines for an invoice.
test('M-9: 200 lines of 0.01 are exactly 2.00', () => {
  const line: InvoiceLine = { quantity: '1', unit_price: '0.01', discount: '0', tax_type_code: '06', percentage: '0.00' }

  const amounts = calculateInvoice(Array.from({ length: 200 }, () => line), false)

  expect(amounts.lines).toHaveLength(200)
  expect(amounts.tax_subtotals).toEqual([{ tax_type_code: '06', taxable: '2.00', tax: '0.00' }])
  expect(amounts.total_excluding_tax).toBe('2.00')
  expect(amounts.total_payable).toBe('2.00')
})

test('there are enough shared cases', () => {
  expect(vectors.length).toBeGreaterThanOrEqual(FEWEST_MONEY_VECTORS)
})
