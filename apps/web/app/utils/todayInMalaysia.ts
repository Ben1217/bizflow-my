/** Today as YYYY-MM-DD in Malaysia, also when the computer is set to another time zone. */
export function todayInMalaysia() {
  const parts = new Intl.DateTimeFormat('en', {
    year: 'numeric', month: '2-digit', day: '2-digit', timeZone: 'Asia/Kuala_Lumpur',
  }).formatToParts(new Date())
  const part = (type: string) => parts.find(item => item.type === type)?.value

  return `${part('year')}-${part('month')}-${part('day')}`
}
