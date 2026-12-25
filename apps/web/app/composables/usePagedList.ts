export interface Paged<T> {
  data: T[]
  meta: { current_page: number, last_page: number, total: number }
}

// Extra is what an endpoint sends beside the list.
// The page number and filters live in the address, so the back button and a reload keep them.
export function usePagedList<T, Extra = unknown>(url: string, filters: string[] = []) {
  const route = useRoute()
  const query = computed(() => Object.fromEntries(
    ['page', ...filters].map(name => [name, route.query[name] || undefined]),
  ))
  const { data, error, status, refresh } = useFetch<Paged<T> & Extra>(url, { query })

  // Deleting the last record of the last page leaves that page empty.
  watch(data, (list) => {
    if (list && list.meta.current_page > list.meta.last_page) {
      navigateTo({ query: { ...route.query, page: list.meta.last_page } }, { replace: true })
    }
  })

  return {
    list: data,
    error,
    refresh,
    isLoading: computed(() => status.value === 'idle' || status.value === 'pending'),
  }
}
