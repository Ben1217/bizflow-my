export type FieldErrors = Partial<Record<string, string[]>>

const HTTP_CONFLICT = 409
const HTTP_UNPROCESSABLE = 422

/**
 * Saves and deletes one kind of record.
 *
 * @param noun what the messages call the record, for example "tax rate"
 */
export function useRecordRequests(noun: string) {
  const fieldErrors = ref<FieldErrors>({})
  const requestError = ref('')
  const isPending = ref(false)

  async function send(url: string, method: 'POST' | 'PUT' | 'DELETE', body?: Record<string, unknown>) {
    const action = method === 'DELETE' ? 'deleted' : 'saved'
    isPending.value = true
    requestError.value = ''
    fieldErrors.value = {}

    try {
      const response = await $fetch.raw<{ message?: string, errors?: FieldErrors }>(url, {
        method,
        body,
        // A rejected field answers 422 with a body that says which one, so keep the body.
        ignoreResponseError: true,
      })
      if (response.ok) {
        return true
      }
      if (response.status === HTTP_UNPROCESSABLE && response._data?.errors) {
        fieldErrors.value = response._data.errors
        requestError.value = `The ${noun} was not ${action}. Check the marked fields.`
      }
      else if (response.status === HTTP_CONFLICT && response._data?.message) {
        // Trying again would not help, so the server says what is in the way.
        requestError.value = response._data.message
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
    return false
  }

  return { fieldErrors, requestError, isPending, send }
}
