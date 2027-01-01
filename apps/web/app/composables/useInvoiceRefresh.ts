import type { Invoice } from './useInvoiceForm'
import type { DocumentNoun, Note } from './useNote'

const FAST_MS = 5_000
const SLOW_MS = 30_000
const FAST_FOR_MS = 120_000
// A request that hangs would otherwise stop the refresh.
const TIMEOUT_MS = 15_000

// Logged out, no longer allowed, or gone. Asking again does not help.
const FINAL_ERRORS = [401, 403, 404]

/**
 * Reads an invoice or note again and again while it waits for LHDN, and only from our own server. It stops when there is a
 * result, the user is needed, the tab is hidden or the page is left.
 *
 * @param invoice what the page shows now
 * @param show replaces it with a newer one
 * @param noun what kind of document it is
 */
export function useInvoiceRefresh<AnyDocument extends Invoice | Note>(
  invoice: Readonly<Ref<AnyDocument | undefined>>,
  show: (invoice: AnyDocument) => void,
  noun: DocumentNoun = 'invoice',
) {
  const paths = useCompanyPaths()
  const isWaiting = computed(() => {
    const { status, lhdn } = invoice.value ?? {}
    return (status === 'queued' || status === 'submitted') && Boolean(lhdn?.is_connected) && !lhdn?.attention
  })

  let timer: ReturnType<typeof setTimeout> | undefined
  let fastSince = Date.now()
  let isAsking = false
  let isOver = false

  function plan() {
    clearTimeout(timer)
    if (isWaiting.value && !isAsking && !isOver && !document.hidden) {
      timer = setTimeout(refresh, Date.now() - fastSince < FAST_FOR_MS ? FAST_MS : SLOW_MS)
    }
  }

  async function refresh() {
    clearTimeout(timer)
    const asked = invoice.value
    if (!asked || !isWaiting.value || isAsking || isOver) {
      return
    }
    isAsking = true
    try {
      const { data } = await $fetch<{ data: AnyDocument }>(`${paths.api}/${documentFolder(noun)}/${encodeURIComponent(asked.id)}`, {
        timeout: TIMEOUT_MS,
        retry: false,
      })
      // After a payment or another action of the user this answer may be older than what the page shows.
      if (invoice.value === asked && !isOver) {
        show(data)
      }
    }
    catch (error) {
      // The page stays as it was, and the next refresh tries again.
      isOver ||= FINAL_ERRORS.includes((error as { status?: number }).status ?? 0)
    }
    finally {
      isAsking = false
      plan()
    }
  }

  function startFast() {
    fastSince = Date.now()
    plan()
  }

  function onVisibilityChange() {
    if (document.hidden) {
      clearTimeout(timer)
    }
    else {
      refresh()
    }
  }

  watch(isWaiting, plan)
  watch(() => invoice.value?.status, startFast)
  watch(useSessionExpired(), (isExpired) => {
    if (!isExpired) {
      isOver = false
      plan()
    }
  })
  onMounted(() => {
    document.addEventListener('visibilitychange', onVisibilityChange)
    startFast()
  })
  onBeforeUnmount(() => {
    isOver = true
    clearTimeout(timer)
    document.removeEventListener('visibilitychange', onVisibilityChange)
  })

  return { isWaiting, startFast }
}
