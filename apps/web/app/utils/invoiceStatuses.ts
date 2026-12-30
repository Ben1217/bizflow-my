export type InvoiceStatus = 'draft' | 'queued' | 'needs_reconciliation' | 'submitted' | 'valid' | 'invalid' | 'rejected' | 'cancelled'

/** The same statuses as apps/api/app/Enums/DocumentStatus.php, in the order of the tabs. */
export const invoiceStatuses: { value: InvoiceStatus, label: string }[] = [
  { value: 'draft', label: 'Draft' },
  { value: 'queued', label: 'Queued' },
  { value: 'needs_reconciliation', label: 'Reconciliation Required' },
  { value: 'submitted', label: 'Submitted' },
  { value: 'valid', label: 'Valid' },
  { value: 'invalid', label: 'Invalid' },
  { value: 'rejected', label: 'Rejected' },
  { value: 'cancelled', label: 'Cancelled' },
]

/** Only what LHDN refused, the same as in DocumentStatus.php. */
export function isCorrectable(status: InvoiceStatus) {
  return status === 'invalid' || status === 'rejected'
}

export function invoiceStatusLabel(status: InvoiceStatus): string | undefined {
  return invoiceStatuses.find(({ value }) => value === status)?.label
}
