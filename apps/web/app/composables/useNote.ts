import type { CancelOutcome, Invoice, InvoicePartyDetails, InvoiceSubmission } from './useInvoiceForm'

/** What messages call the two kinds of note. */
export type NoteNoun = 'credit note' | 'debit note'
export type DocumentNoun = 'invoice' | NoteNoun

type NoteLine = Invoice['lines'][number] & {
  // The position on the invoice.
  original_line: number
}

type CreditNoteLine = NoteLine & {
  credits: 'quantity' | 'amount'
  // Empty when only an amount is credited.
  goods_returned: boolean | null
}

export interface Note<Line extends NoteLine = NoteLine> extends Omit<InvoiceAmounts, 'lines'> {
  id: string
  number: string
  status: NoteStatus
  reason: string
  issue_date: string
  invoice: { id: string, number: string, status: InvoiceStatus }
  seller: InvoicePartyDetails
  buyer: InvoicePartyDetails
  lines: Line[]
  cancelled_at: string | null
  cancel_reason: string | null
  // Set while LHDN was asked to cancel it and gave no clear answer.
  cancel_requested_at: string | null
  cancel_outcome: CancelOutcome | null
  // Until when LHDN allows it, only for a valid note.
  cancellable_until: string | null
  is_too_late_to_cancel: boolean
  lhdn: InvoiceSubmission
}

export type CreditNote = Note<CreditNoteLine>
export type DebitNote = Note

export interface NotePreview extends Omit<InvoiceAmounts, 'lines'> {
  lines: { line: number, taxable: string, tax: string, total: string }[]
}

/** A checked note, which the user still has to confirm. */
export interface ReviewedNote<LineInput extends { line: number } = { line: number }> {
  reason: string
  input: LineInput[]
  preview: NotePreview
}

/** Where the API and the pages keep one kind of document. */
export const documentFolder = (noun: DocumentNoun) => noun.replace(' ', '-') + 's'

/** The ID of the note that the user issued just now, so that its page can say so. */
export const useJustIssuedNote = () => useState('just-issued-note', () => '')
