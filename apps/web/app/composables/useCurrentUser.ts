export interface CurrentUser {
  user: { id: string, name: string, email: string }
  companies: { id: string, name: string }[]
  abilities: string[]
}

export const CURRENT_USER_KEY = 'current-user'

export function useCurrentUser() {
  return useFetch<{ data: CurrentUser }>('/api/auth/me', { key: CURRENT_USER_KEY })
}
