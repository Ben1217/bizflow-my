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

test('there are enough shared cases', () => {
  expect(vectors.length).toBeGreaterThanOrEqual(FEWEST_MONEY_VECTORS)
})
