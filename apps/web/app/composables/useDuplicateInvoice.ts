import type { Invoice } from './useInvoiceForm'

/** Makes a new draft of an invoice, and opens it. */
export function useDuplicateInvoice() {
  const paths = useCompanyPaths()
  const { requestError, isPending, request } = useRecordRequests('copy')

  async function duplicate(id: string) {
    // A double click arrives before the button is disabled.
    if (isPending.value) {
      return
    }
    const response = await request<{ data: Invoice }>(`${paths.api}/invoices/${encodeURIComponent(id)}/duplicate`, 'POST')

    if (response?.body) {
      await navigateTo(`${paths.page}/invoices/${response.body.data.id}`)
    }
  }

  return { requestError, isPending, duplicate }
}
