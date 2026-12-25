/** For a date without a time, such as 2027-01-31. It is read as UTC, so it must also be shown in UTC. */
export function formatDate(date: string) {
  return new Date(date).toLocaleDateString('en-MY', { dateStyle: 'medium', timeZone: 'UTC' })
}
