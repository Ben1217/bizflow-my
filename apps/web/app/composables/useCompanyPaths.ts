// Encoded, so an ID in the address cannot point a request or link somewhere else.
export function useCompanyPaths() {
  const route = useRoute()
  const company = encodeURIComponent(String(route.params.company))

  return { api: `/api/companies/${company}`, page: `/companies/${company}` }
}
