/** Puts commas between the thousands. The amount stays text, because a number can lose decimals. */
export function formatMoney(amount: string) {
  return amount.replace(/\B(?=(\d{3})+\.)/g, ',')
}

/** Leaves out needless zeros, but always keeps two decimals: 19.9000 becomes 19.90. */
export function formatPrice(price: string) {
  return price.replace(/(\.\d{2}\d*?)0+$/, '$1')
}
