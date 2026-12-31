import type { InvoiceStatus } from './invoiceStatuses'

/** A note is never a draft. One from before the app sent notes to LHDN is not sent until the user asks for it. */
export type NoteStatus = 'not_sent' | Exclude<InvoiceStatus, 'draft'>

export function noteStatusLabel(status: NoteStatus | InvoiceStatus): string | undefined {
  return status === 'not_sent' ? 'Issued, not sent to LHDN' : invoiceStatusLabel(status)
}

/** LHDN refused it, but it counts until the user cancels it. */
export function isRefusedNote(status: NoteStatus | InvoiceStatus) {
  return status !== 'not_sent' && isCorrectable(status)
}
