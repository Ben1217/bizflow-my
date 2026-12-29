import type { CorrectionChange, CorrectionPreview } from '~/composables/useInvoiceCorrection'

export interface ChangeRow {
  label: string
  before: string
  after: string
  isHidden?: boolean
}

const NOTHING = '–'

const HEADER_LABELS: Record<string, string> = {
  due_date: 'Due date',
  payment_terms: 'Payment terms',
  notes: 'Notes',
  round_to_five_sen: 'Round the total to five sen',
}

const TOTAL_LABELS: Record<string, string> = {
  total_excluding_tax: 'Total excluding tax',
  total_tax: 'Tax',
  total_including_tax: 'Total including tax',
  rounding: 'Rounding',
  total_payable: 'Total payable',
}

const PARTY_LABELS: Record<string, string> = {
  name: 'Name',
  tin: 'TIN',
  id_type: 'ID type',
  id_value: 'ID number',
  registration_type: 'Registration type',
  registration_number: 'Registration number',
  sst_number: 'SST number',
  msic_code: 'MSIC code',
  address_line_1: 'Address line 1',
  address_line_2: 'Address line 2',
  address_line_3: 'Address line 3',
  postcode: 'Postcode',
  city: 'City',
  state: 'State code',
  country_code: 'Country',
  phone: 'Phone',
  email: 'Email',
  is_general_public: 'General public',
}

const LINE_LABELS: Record<string, string> = {
  product_sku: 'Product',
  description: 'Description',
  classification_code: 'Classification',
  unit_code: 'Unit code',
  quantity: 'Quantity',
  unit_price: 'Unit price',
  discount: 'Discount',
  tax_name: 'Tax rate',
  tax_type_code: 'Tax type',
  tax_percentage: 'Tax percentage',
  tax_exemption_reason: 'Reason for the exemption',
  total: 'Total',
}

const inRinggit = (amount: string) => `RM ${formatMoney(amount)}`

const FORMATS: Record<string, (value: string) => string> = {
  due_date: formatDate,
  quantity: formatQuantity,
  unit_price: price => inRinggit(formatPrice(price)),
  discount: inRinggit,
  total: inRinggit,
  tax_type_code: code => taxTypeLabel(code) ?? code,
  tax_percentage: formatPercentage,
  id_type: idTypeLabel,
  registration_type: idTypeLabel,
  ...Object.fromEntries(Object.keys(TOTAL_LABELS).map(name => [name, inRinggit])),
}

function idTypeLabel(type: string) {
  return idTypes.find(({ value }) => value === type)?.label ?? type
}

/** 8.00 becomes 8%. */
export function formatPercentage(percentage: string) {
  return `${formatQuantity(percentage)}%`
}

/** The name of a detail of the customer or the company, as the user knows it from their forms. */
export function partyFieldLabel(field: string) {
  return PARTY_LABELS[field] ?? field
}

function textOf(field: string, value: CorrectionChange['before']) {
  if (typeof value === 'boolean') {
    return value ? 'Yes' : 'No'
  }
  return value ? (FORMATS[field]?.(value) ?? value) : NOTHING
}

function rowOf(label: string, field: string, change: CorrectionChange): ChangeRow {
  return { label, before: textOf(field, change.before), after: textOf(field, change.after), isHidden: change.is_hidden }
}

function headerRow(change: CorrectionChange): ChangeRow {
  const [party, field] = change.field.split('.')
  return field
    ? rowOf(`${party === 'customer' ? 'Customer' : 'Company'}: ${partyFieldLabel(field)}`, field, change)
    : rowOf(HEADER_LABELS[change.field] ?? TOTAL_LABELS[change.field] ?? change.field, change.field, change)
}

function lineRows(line: CorrectionPreview['lines'][number]): ChangeRow[] {
  switch (line.type) {
    case 'added':
      return [{ label: `Line ${line.line}: ${line.description}`, before: NOTHING, after: `New, ${inRinggit(line.total)}` }]
    case 'removed':
      return [{ label: `Old line ${line.saved_line}: ${line.description}`, before: inRinggit(line.total), after: 'Removed' }]
    default:
      return line.changes.map(change => rowOf(`Line ${line.line}: ${LINE_LABELS[change.field] ?? change.field}`, change.field, change))
  }
}

/** What a correction changes, in the order of the form, with the totals last. */
export function correctionRows({ changes, lines }: CorrectionPreview): ChangeRow[] {
  const isTotal = ({ field }: CorrectionChange) => field in TOTAL_LABELS
  return [
    ...changes.filter(change => !isTotal(change)).map(headerRow),
    ...lines.flatMap(lineRows),
    ...changes.filter(isTotal).map(headerRow),
  ]
}
