const TIME_ZONE = 'Asia/Kuala_Lumpur'

/** Shown beside an earlier time, so it has a date only when that is another day in Malaysia. */
export function formatLaterTime(time: string, earlier: string) {
  const day = (moment: string) => new Date(moment).toLocaleDateString('en-MY', { timeZone: TIME_ZONE })

  return day(time) === day(earlier)
    ? new Date(time).toLocaleTimeString('en-MY', { timeStyle: 'short', timeZone: TIME_ZONE })
    : formatDateTime(time)
}
