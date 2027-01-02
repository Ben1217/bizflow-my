/** An invoice as the API sends it for lists, see apps/api/app/Http/Resources/InvoiceListResource.php. */
export interface InvoiceRow {
  id: string
  // Empty until the invoice is issued.
  number: string | null
  status: InvoiceStatus
  needs_attention: boolean
  customer_name: string | null
  issue_date: string | null
  due_date: string | null
  total_payable: string
  // Missing on a draft.
  payment_status?: PaymentStatus
  updated_at: string
}

/** Tells a screen reader which invoice a link or button belongs to. */
export function invoiceName({ number, customer_name: customer }: InvoiceRow) {
  return number ?? (customer ? `the draft for ${customer}` : 'the draft without a customer')
}
