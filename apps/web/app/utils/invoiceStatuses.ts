export type InvoiceStatus = 'draft' | 'queued'

/** The same statuses as apps/api/app/Enums/DocumentStatus.php, in the order of the tabs. */
export const invoiceStatuses: { value: InvoiceStatus, label: string }[] = [
  { value: 'draft', label: 'Draft' },
  { value: 'queued', label: 'Queued' },
]

export function invoiceStatusLabel(status: InvoiceStatus): string | undefined {
  return invoiceStatuses.find(({ value }) => value === status)?.label
}
