import type { Invoice, InvoicePartyDetails } from './useInvoiceForm'

type CreditNoteLine = Invoice['lines'][number] & {
  // The position on the invoice.
  original_line: number
  credits: 'quantity' | 'amount'
  // Empty when only an amount is credited.
  goods_returned: boolean | null
}

export interface CreditNote extends Omit<InvoiceAmounts, 'lines'> {
  id: string
  number: string
  status: CreditNoteStatus
  reason: string
  issue_date: string
  invoice: { id: string, number: string, status: InvoiceStatus }
  seller: InvoicePartyDetails
  buyer: InvoicePartyDetails
  lines: CreditNoteLine[]
  cancelled_at: string | null
  cancel_reason: string | null
}

/** The ID of the note that the user issued just now, so that its page can say so. */
export const useJustIssuedNote = () => useState('just-issued-note', () => '')
