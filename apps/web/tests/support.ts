import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { setResponseStatus, type H3Event } from 'h3'

export function field(page: VueWrapper, label: string) {
  const match = page.findAll('label').find(item => item.text() === label)
  if (!match) {
    throw new Error(`No field is labelled "${label}".`)
  }
  return page.get<HTMLInputElement>(`#${match.attributes('for')}`)
}

export function errorBeside(page: VueWrapper, label: string) {
  const input = field(page, label)
  return input.attributes('aria-invalid') === 'true'
    ? page.get(`#${input.attributes('aria-describedby')}`).text()
    : undefined
}

/** What a browser does when Esc is pressed twice: the second time it does not ask, so "cancel" cannot stop it. */
export async function forceClose(page: VueWrapper) {
  page.get<HTMLDialogElement>('dialog').element.close()
  await flushPromises()
}

export const isOpen = (page: VueWrapper) => page.find<HTMLDialogElement>('dialog').exists() && page.get<HTMLDialogElement>('dialog').element.open

export function failWith(status: number, body: unknown) {
  return (event: H3Event) => {
    setResponseStatus(event, status)
    return body
  }
}
