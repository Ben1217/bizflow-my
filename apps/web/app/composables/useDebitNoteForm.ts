import type { Invoice } from './useInvoiceForm'
import type { NotePreview, ReviewedNote } from './useNote'

export interface DebitLine {
  // On the invoice, starting at 1.
  position: number
  description: string | null
  // Empty when the note leaves this line out.
  amount: string
}

type ReviewedDebitNote = ReviewedNote<{ line: number, amount: string }>

/** Holds a new debit note for an invoice, and has the server work out its amounts. */
export function useDebitNoteForm(invoice: Invoice) {
  const url = `${useCompanyPaths().api}/invoices/${encodeURIComponent(invoice.id)}/debit-notes`
  const { fieldErrors, requestError, isPending, refuse, request } = useRecordRequests('debit note')

  const reason = ref('')
  const lines = ref<DebitLine[]>(invoice.lines.map(({ description }, index) => ({ position: index + 1, description, amount: '' })))
  const chosen = computed(() => lines.value.filter(({ amount }) => amount.trim() !== ''))
  const isDirty = computed(() => reason.value !== '' || chosen.value.length > 0)

  /** The server names a line by its place among the chosen ones. */
  const errorsOf = (line: DebitLine): string[] | undefined => fieldErrors.value[`lines.${chosen.value.indexOf(line)}.amount`]

  const showRefusal = (errors: FieldErrors) => refuse(errors, 'issued')

  /** Answers null when something is wrong, and then the messages say what. */
  async function review(): Promise<ReviewedDebitNote | null> {
    if (chosen.value.length === 0) {
      await showRefusal({ lines: ['Enter an amount for at least one line.'] })
      return null
    }
    const input = chosen.value.map(({ position, amount }) => ({ line: position, amount: amount.trim() }))
    const sent = { reason: reason.value, input }
    const response = await request<{ data: NotePreview }>(`${url}/preview`, 'POST', { lines: input }, { action: 'issued' })
    return response?.body ? { ...sent, preview: response.body.data } : null
  }

  // An old error would stay beside a value that the user already changed.
  watch([lines, reason], () => {
    fieldErrors.value = {}
    requestError.value = ''
  }, { deep: true })

  return { url, reason, lines, isDirty, errorsOf, fieldErrors, requestError, isPending, review, showRefusal }
}
