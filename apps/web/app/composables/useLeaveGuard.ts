/** Asks before the user leaves a form that nobody saves for them. */
export function useLeaveGuard(isDirty: Readonly<Ref<boolean>>) {
  const mayLeave = () => !isDirty.value || window.confirm('Your changes are not saved. Leave without them?')

  const removeGuard = useRouter().beforeEach((to, from) => to.path === from.path || mayLeave())

  // The browser asks in its own words here.
  function warnBeforeClosing(event: BeforeUnloadEvent) {
    if (isDirty.value) {
      event.preventDefault()
    }
  }

  onMounted(() => window.addEventListener('beforeunload', warnBeforeClosing))
  onBeforeUnmount(() => {
    removeGuard()
    window.removeEventListener('beforeunload', warnBeforeClosing)
  })

  return { mayLeave }
}
