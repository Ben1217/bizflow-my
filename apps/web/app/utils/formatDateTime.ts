/** The server stores times in UTC, and the app shows them in Malaysian time. */
export function formatDateTime(time: string) {
  return new Date(time).toLocaleString('en-MY', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: 'Asia/Kuala_Lumpur',
  })
}
