import type { InvoiceSubmission } from '~/composables/useInvoiceForm'
import type { DocumentNoun } from '~/composables/useNote'

// With these, LHDN already said that the document will not become valid.
const FINAL_PROBLEMS = ['cancelled', 'reasons_missing']

/** Whether the PDF of an issued invoice or note has the QR code of LHDN, or gets it later. */
export function qrCodeHint(noun: DocumentNoun, status: string, lhdn: InvoiceSubmission | null | undefined) {
  if (lhdn?.validation_link) {
    return 'The PDF has LHDN’s QR code.'
  }
  const isWaiting = ['queued', 'submitted'].includes(status) && lhdn?.is_connected && !FINAL_PROBLEMS.includes(lhdn.problem ?? '')
  return isWaiting ? `The PDF gets LHDN’s QR code once LHDN finds the ${noun} valid. Download it again then.` : ''
}
