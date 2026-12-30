import { Decimal } from 'decimal.js'
import type { CreditLeft, Invoice } from './useInvoiceForm'

export interface CreditLine {
  // On the invoice, starting at 1.
  position: number
  details: Invoice['lines'][number]
  credits: string | null
  quantity: string
  amount: string
  goodsReturned: string | null
}

/** What the server expects for each credited line. */
interface CreditLineInput {
  line: number
  quantity?: string
  goods_returned?: boolean
  amount?: string
}

export interface CreditNotePreview extends Omit<InvoiceAmounts, 'lines'> {
  lines: { line: number, taxable: string, tax: string, total: string }[]
}

/** A checked credit note, which the user still has to confirm. */
export interface ReviewedCreditNote {
  reason: string
  input: CreditLineInput[]
  preview: CreditNotePreview
}

const PLAIN_NUMBER = /^\d+(\.\d+)?$/

const isMoreThan = (text: string, limit: string) => PLAIN_NUMBER.test(text.trim()) && new Decimal(text.trim()).greaterThan(limit)

/** Whether goods can come back for this line. A service has none. */
const hasGoods = (line: CreditLine) => line.details.product_id !== null

/** Holds a new credit note for an invoice, and has the server work out its amounts. */
export function useCreditNoteForm(invoice: Invoice) {
  const url = `${useCompanyPaths().api}/invoices/${encodeURIComponent(invoice.id)}`
  const { fieldErrors, requestError, isPending, refuse, request } = useRecordRequests('credit note')

  const reason = ref('')
  const lines = ref<CreditLine[]>(invoice.lines.map((details, index) => (
    { position: index + 1, details, credits: null, quantity: '', amount: '', goodsReturned: null }
  )))
  const limits = shallowRef<CreditLeft[]>(invoice.credit_left ?? [])
  const chosen = computed(() => lines.value.filter(({ credits }) => credits !== null))

  const limitOf = (line: CreditLine) => limits.value.find(({ line: position }) => position === line.position)

  const input = computed(() => chosen.value.map((line): CreditLineInput => line.credits === 'quantity'
    ? { line: line.position, quantity: line.quantity, goods_returned: hasGoods(line) && line.goodsReturned === 'yes' }
    : { line: line.position, amount: line.amount }))
  const isDirty = computed(() => reason.value !== '' || chosen.value.length > 0)

  /** Compares with what the page knows, so that the user sees it while typing. The server checks it again. */
  function limitError(line: CreditLine): string | undefined {
    const limit = limitOf(line)
    if (!limit) {
      return undefined
    }
    if (line.credits === 'quantity' && isMoreThan(line.quantity, limit.quantity)) {
      return `At most ${formatQuantity(limit.quantity)} ${line.details.unit_code ?? ''} can still be credited.`
    }
    if (line.credits === 'amount' && isMoreThan(line.amount, limit.taxable)) {
      return `At most RM ${formatMoney(limit.taxable)} before tax can still be credited.`
    }
    return undefined
  }

  // The server and the checks here name a line by its place among the chosen ones.
  const errorName = (line: CreditLine, name: string) => `lines.${chosen.value.indexOf(line)}.${name}`

  function errorsOf(line: CreditLine, name: 'quantity' | 'amount' | 'goods_returned'): string[] | undefined {
    const overLimit = name === line.credits ? limitError(line) : undefined
    return overLimit ? [overLimit] : fieldErrors.value[errorName(line, name)]
  }

  function ownErrors(): FieldErrors {
    if (chosen.value.length === 0) {
      return { lines: ['Choose at least one line to credit.'] }
    }
    return Object.fromEntries(chosen.value.flatMap((line): [string, string[]][] => {
      const overLimit = limitError(line)
      const asksAboutGoods = line.credits === 'quantity' && hasGoods(line) && line.goodsReturned === null
      return [
        ...(overLimit ? [[errorName(line, line.credits ?? ''), [overLimit]] as [string, string[]]] : []),
        ...(asksAboutGoods ? [[errorName(line, 'goods_returned'), ['Say whether the goods came back.']] as [string, string[]]] : []),
      ]
    }))
  }

  /** Answers null when something is wrong, and then the messages say what. */
  async function review(): Promise<ReviewedCreditNote | null> {
    const errors = ownErrors()
    if (Object.keys(errors).length > 0) {
      await refuse(errors, 'issued')
      return null
    }
    const sent = { reason: reason.value, input: input.value }
    const response = await request<{ data: CreditNotePreview }>(
      `${url}/credit-notes/preview`, 'POST', { lines: sent.input }, { action: 'issued' },
    )
    return response?.body ? { ...sent, preview: response.body.data } : null
  }

  /** After the server refused the note that the user confirmed, for example because someone else credited a line. */
  async function showRefusal(errors: FieldErrors) {
    await refuse(errors, 'issued')
    try {
      const { data } = await $fetch<{ data: Invoice }>(url)
      limits.value = data.credit_left ?? []
    }
    catch {
      // The errors above already say what is wrong. Only the limits beside the lines stay as they were.
    }
  }

  // An old error would stay beside a value that the user already changed.
  watch([lines, reason], () => {
    fieldErrors.value = {}
    requestError.value = ''
  }, { deep: true })

  return {
    url, reason, lines, limitOf, hasGoods, isDirty, errorsOf, fieldErrors, requestError, isPending, review, showRefusal,
  }
}
