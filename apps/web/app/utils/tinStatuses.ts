export type TinStatus = 'not_checked' | 'valid' | 'invalid'

/** The same statuses as apps/api/app/Enums/TinStatus.php. */
const labels: Record<TinStatus, string> = {
  not_checked: 'Not checked',
  valid: 'Matches',
  invalid: 'Does not match',
}

export function tinStatusLabel(status: TinStatus) {
  return labels[status]
}
