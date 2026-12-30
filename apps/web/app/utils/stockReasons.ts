// The reasons a user can choose, as in apps/api/app/Enums/StockReason.php.
export const OPENING_BALANCE = 'opening_balance'

export const stockReasons = [
  { value: OPENING_BALANCE, label: 'Opening balance', quantityLabel: 'Opening quantity' },
  { value: 'stocktake', label: 'Stocktake', quantityLabel: 'Counted quantity' },
  { value: 'damage', label: 'Damage', quantityLabel: 'Quantity damaged' },
  { value: 'receipt', label: 'Receipt', quantityLabel: 'Quantity received' },
]

// Not in the list above, because nobody can choose them: only issuing and cancelling an invoice or a credit
// note makes them.
const documentReasons = [
  { value: 'sale', label: 'Sale' },
  { value: 'sale_cancelled', label: 'Sale cancelled' },
  { value: 'goods_returned', label: 'Goods returned' },
  { value: 'return_cancelled', label: 'Goods return cancelled' },
]

export function stockReasonLabel(reason: string) {
  return [...stockReasons, ...documentReasons].find(item => item.value === reason)?.label ?? reason
}
