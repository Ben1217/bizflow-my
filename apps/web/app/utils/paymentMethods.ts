// LHDN's payment mode codes: https://sdk.myinvois.hasil.gov.my/codes/payment-methods/ (read 2026-12-26)
export const paymentMethods = [
  { value: '01', label: 'Cash' },
  { value: '02', label: 'Cheque' },
  { value: '03', label: 'Bank transfer' },
  { value: '04', label: 'Credit card' },
  { value: '05', label: 'Debit card' },
  { value: '06', label: 'E-wallet' },
  { value: '07', label: 'Digital bank' },
  { value: '08', label: 'Others' },
]

export function paymentMethodLabel(code: string) {
  return paymentMethods.find(method => method.value === code)?.label ?? code
}
