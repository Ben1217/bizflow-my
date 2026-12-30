/** The ID of an input on an invoice line, which InvoiceFields also uses to move the focus. */
export function lineFieldId(lineKey: number, field: string) {
  return `line-${lineKey}-${field}`
}
