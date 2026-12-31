import type { Invoice } from '~/composables/useInvoiceForm'

/** Whether an invoice can have credit or debit notes: LHDN found it valid, and was not asked to cancel it. */
export function canHaveNotes({ status, cancellation }: Pick<Invoice, 'status' | 'cancellation'>): boolean {
  return status === 'valid' && !cancellation?.requested_at
}
