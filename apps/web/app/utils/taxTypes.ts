// LHDN's tax type codes: https://sdk.myinvois.hasil.gov.my/codes/tax-types/ (read 2026-12-25)
export const taxTypes = [
  { value: '01', label: 'Sales Tax' },
  { value: '02', label: 'Service Tax' },
  { value: '03', label: 'Tourism Tax' },
  { value: '04', label: 'High-Value Goods Tax' },
  { value: '05', label: 'Sales Tax on Low Value Goods' },
  { value: '06', label: 'Not Applicable' },
  { value: 'E', label: 'Tax exemption' },
]

export const EXEMPT_TAX_TYPE = 'E'

export function taxTypeLabel(code: string) {
  return taxTypes.find(type => type.value === code)?.label ?? code
}
