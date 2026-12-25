/** Leaves out needless zeros: 38.0000 becomes 38. The quantity stays text, because a number can lose decimals. */
export function formatQuantity(quantity: string) {
  return quantity.includes('.') ? quantity.replace(/\.?0+$/, '') : quantity
}
