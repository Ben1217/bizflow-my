/** Where to go after the login. An address in a link can be made by anyone, so it must stay inside the app. */
export function safeNextPath(next: unknown) {
  // Browsers read "//" and "/\" at the start as another website.
  return typeof next === 'string' && /^\/(?![/\\])/.test(next) ? next : '/'
}
