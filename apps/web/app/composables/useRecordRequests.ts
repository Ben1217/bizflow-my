export type FieldErrors = Partial<Record<string, string[]>>

const HTTP_CONFLICT = 409
const HTTP_UNPROCESSABLE = 422
const HTTP_TOO_MANY_REQUESTS = 429
const HTTP_BAD_GATEWAY = 502
const HTTP_UNAVAILABLE = 503

/**
 * Saves and deletes one kind of record.
 *
 * @param noun what the messages call the record, for example "tax rate"
 */
export function useRecordRequests(noun: string) {
  const fieldErrors = ref<FieldErrors>({})
  const requestError = ref('')
  const isPending = ref(false)
  // Whether the last request was refused because of what is saved now.
  const hasConflict = ref(false)
  // Whether the last request was saved, but the server cannot do the rest now.
  const isDelayed = ref(false)

  function showFieldErrors(errors: FieldErrors, action = 'saved') {
    fieldErrors.value = errors
    requestError.value = `The ${noun} was not ${action}. Check the marked fields.`
  }

  /** Shows errors that the form found itself, without a request. */
  async function refuse(errors: FieldErrors, action?: string) {
    // RecordForm moves the focus to the wrong field when a save attempt ends, so this counts as one.
    isPending.value = true
    await nextTick()
    showFieldErrors(errors, action)
    isPending.value = false
  }

  /** Answers null when the request failed, and then the messages say why. */
  async function request<T>(
    url: string,
    method: 'POST' | 'PUT' | 'DELETE',
    body?: Record<string, unknown>,
    // The action is what the messages say was not done.
    { action = method === 'DELETE' ? 'deleted' : 'saved', headers }: { action?: string, headers?: Record<string, string> } = {},
  ): Promise<{ body: T | undefined } | null> {
    isPending.value = true
    requestError.value = ''
    fieldErrors.value = {}
    hasConflict.value = false
    isDelayed.value = false

    try {
      const response = await $fetch.raw<T & { message?: string, errors?: FieldErrors }>(url, {
        method,
        body,
        headers,
        // A rejected field answers 422 with a body that says which one, so keep the body.
        ignoreResponseError: true,
      })
      if (response.ok) {
        return { body: response._data }
      }
      if (response.status === HTTP_UNPROCESSABLE && response._data?.errors) {
        showFieldErrors(response._data.errors, action)
      }
      else if (response.status === HTTP_CONFLICT && response._data?.message) {
        // Trying again would not help, so the server says what is in the way.
        requestError.value = response._data.message
        hasConflict.value = true
      }
      else if (response.status === HTTP_TOO_MANY_REQUESTS) {
        const seconds = Number(response.headers.get('Retry-After'))
        requestError.value = `Too many attempts. ${seconds > 0 ? `Wait ${seconds} seconds` : 'Wait a minute'} and try again.`
      }
      else if (response.status === HTTP_BAD_GATEWAY && response._data?.message) {
        // Another service such as LHDN did not answer, and the message says which one.
        requestError.value = response._data.message
      }
      else if (response.status === HTTP_UNAVAILABLE && response._data?.message) {
        requestError.value = response._data.message
        isDelayed.value = true
      }
      else {
        requestError.value = `The ${noun} could not be ${action}. Try again.`
      }
    }
    catch {
      // Only a lost connection ends up here, and the message below is all the user can act on.
      requestError.value = `The ${noun} could not be ${action}. Check your connection and try again.`
    }
    finally {
      isPending.value = false
    }
    return null
  }

  /** For forms that need no answer, only whether it worked. */
  async function send(...options: Parameters<typeof request>) {
    return await request(...options) !== null
  }

  return { fieldErrors, requestError, isPending, hasConflict, isDelayed, refuse, request, send }
}
