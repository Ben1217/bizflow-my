/** A credit note has only these, see apps/api/app/Enums/DocumentStatus.php. */
const labels = {
  not_sent: 'Issued, not sent to LHDN',
  cancelled: 'Cancelled',
}

export type CreditNoteStatus = keyof typeof labels

export function creditNoteStatusLabel(status: CreditNoteStatus): string {
  return labels[status]
}
