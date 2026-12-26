/** The same statuses as apps/api/app/Enums/PaymentStatus.php. */
const labels = {
  unpaid: 'Unpaid',
  partial: 'Partially paid',
  paid: 'Paid',
}

export type PaymentStatus = keyof typeof labels

export function paymentStatusLabel(status: PaymentStatus): string {
  return labels[status]
}
