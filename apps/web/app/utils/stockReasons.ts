// The same reasons as in apps/api/app/Enums/StockReason.php.
export const OPENING_BALANCE = 'opening_balance'

export const stockReasons = [
  { value: OPENING_BALANCE, label: 'Opening balance', quantityLabel: 'Opening quantity' },
  { value: 'stocktake', label: 'Stocktake', quantityLabel: 'Counted quantity' },
  { value: 'damage', label: 'Damage', quantityLabel: 'Quantity damaged' },
  { value: 'receipt', label: 'Receipt', quantityLabel: 'Quantity received' },
]

export function stockReasonLabel(reason: string) {
  return stockReasons.find(item => item.value === reason)?.label ?? reason
}
