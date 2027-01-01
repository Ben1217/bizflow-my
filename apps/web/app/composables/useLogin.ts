/** Logs in. Answers whether it worked, and otherwise the messages say why. */
export function useLogin() {
  const { fieldErrors, requestError, isPending, send } = useRecordRequests('login')

  const isExpired = useSessionExpired()

  async function logIn(email: string, password: string) {
    const isLoggedIn = await send('/api/auth/login', 'POST', { email, password }, { action: 'completed' })
    if (isLoggedIn) {
      isExpired.value = false
    }
    return isLoggedIn
  }

  return { fieldErrors, requestError, isPending, logIn }
}
