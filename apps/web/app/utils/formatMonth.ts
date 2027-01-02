/** For a month such as 2027-01. It is read as UTC, so it must also be shown in UTC. */
export function formatMonth(month: string, year?: 'numeric') {
  return new Date(`${month}-01`).toLocaleDateString('en-MY', { month: 'short', year, timeZone: 'UTC' })
}
