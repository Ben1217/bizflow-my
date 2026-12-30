import type { CreditLeft } from '~/composables/useInvoiceForm'

/** Whether an invoice can have another credit note. The server sends no lines when its status does not allow one. */
export function hasCreditLeft({ credit_left: lines }: { credit_left?: CreditLeft[] }): boolean {
  return lines?.some(({ taxable }) => Number(taxable) > 0) ?? false
}
