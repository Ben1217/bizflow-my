import { expect, test } from 'vitest'
import { formatMoney, formatPrice } from '~/utils/formatMoney'
import { previewInvoice } from '~/utils/previewInvoice'

const line = { quantity: '1', unit_price: '10', discount: '0', tax_type_code: null, percentage: null }

test.each([
  ['0.00', '0.00'],
  ['999.99', '999.99'],
  ['1000.00', '1,000.00'],
  ['-1234567.05', '-1,234,567.05'],
  ['9999999999999.99', '9,999,999,999,999.99'],
])('writes %s as %s', (amount, text) => {
  expect(formatMoney(amount)).toBe(text)
})

test.each([
  ['19.9000', '19.90'],
  ['0.0125', '0.0125'],
  ['5.0000', '5.00'],
  ['1.2340', '1.234'],
])('shortens the price %s to %s', (price, text) => {
  expect(formatPrice(price)).toBe(text)
})

test.each(['', 'abc', '-1', '1e3', '1,000', '1.00001', '.'])('shows no totals while a quantity is "%s"', (quantity) => {
  const preview = previewInvoice([line, { ...line, quantity }], false)

  expect(preview.lines[0]?.total).toBe('10.00')
  expect(preview.lines[1]).toBeNull()
  expect(preview.totals).toBeNull()
})

test('shows no totals while a discount is more than its line', () => {
  expect(previewInvoice([{ ...line, discount: '10.01' }], false).totals).toBeNull()
  expect(previewInvoice([{ ...line, discount: '10.00' }], false).totals?.total_payable).toBe('0.00')
})

test('calculates the totals once every line is complete', () => {
  const preview = previewInvoice([line, { ...line, quantity: '.5' }, { ...line, unit_price: '0.03' }], true)

  expect(preview.totals?.total_including_tax).toBe('15.03')
  expect(preview.totals?.total_payable).toBe('15.05')
})
