const HTTP_UNAUTHORIZED = 401
const PAGES_WITHOUT_LOGIN = ['/login', '/logout', '/forgot-password', '/reset-password']

/**
 * Notices in one place that the user is not logged in. It wraps the fetch of the browser, which $fetch and useFetch both use,
 * so no request can forget it.
 */
export default defineNuxtPlugin(() => {
  const router = useRouter()
  const isExpired = useSessionExpired()
  const { data: currentUser } = useNuxtData(CURRENT_USER_KEY)
  const browserFetch = window.fetch

  window.fetch = async (...request) => {
    const response = await browserFetch(...request)
    if (response.status === HTTP_UNAUTHORIZED && isOwnApi(request[0])) {
      askForLogin()
    }
    return response
  }

  function askForLogin() {
    const { path, fullPath } = router.currentRoute.value
    if (PAGES_WITHOUT_LOGIN.includes(path)) {
      return
    }
    if (currentUser.value) {
      // The page may have changes that are not saved, so it stays open.
      isExpired.value = true
    }
    else {
      router.push({ path: '/login', query: { next: fullPath } })
    }
  }
})

function isOwnApi(request: RequestInfo | URL) {
  const url = new URL(request instanceof Request ? request.url : request, window.location.origin)
  return url.origin === window.location.origin && url.pathname.startsWith('/api/')
}
