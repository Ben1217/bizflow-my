import type { Paged } from './usePagedList'

export interface TaxRateOption {
  id: string
  name: string
  tax_type_code: string
  percentage: string
}

// The server sends tax rates in pages, but a choice list needs them all.
export function useAllTaxRates() {
  const url = `${useCompanyPaths().api}/tax-rates`

  return useAsyncData(`all:${url}`, async () => {
    const rates: TaxRateOption[] = []
    let page = 1
    let lastPage: number
    do {
      const list = await $fetch<Paged<TaxRateOption>>(url, { query: { page } })
      rates.push(...list.data)
      lastPage = list.meta.last_page
      page++
    } while (page <= lastPage)
    return rates
  })
}
