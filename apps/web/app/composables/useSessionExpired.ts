/** Whether the login ended while the user had a page open. The layout then asks for the password, on top of the page. */
export function useSessionExpired() {
  return useState('session-expired', () => false)
}
