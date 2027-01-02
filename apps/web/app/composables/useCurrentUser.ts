export interface CurrentUser {
  user: { id: string, name: string, email: string }
  companies: { id: string, name: string }[]
  abilities: string[]
}

export const CURRENT_USER_KEY = 'current-user'

export function useCurrentUser() {
  // The layout and the start page ask at the same moment, and one answer is enough for both.
  return useFetch<{ data: CurrentUser }>('/api/auth/me', { key: CURRENT_USER_KEY, dedupe: 'defer' })
}
