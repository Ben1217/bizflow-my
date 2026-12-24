export interface CurrentUser {
  user: { id: string, name: string, email: string }
  companies: { id: string, name: string }[]
  abilities: string[]
}

export function useCurrentUser() {
  return useFetch<{ data: CurrentUser }>('/api/auth/me', { key: 'current-user' })
}
