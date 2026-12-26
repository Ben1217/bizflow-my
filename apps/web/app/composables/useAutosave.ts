import type { Ref } from 'vue'

const AUTOSAVE_DELAY_MS = 1000

interface Options {
  /** What a save sends, as text. */
  content: Readonly<Ref<string>>
  isDirty: Readonly<Ref<boolean>>
  isPending: Readonly<Ref<boolean>>
  hasConflict: Readonly<Ref<boolean>>
  save: () => Promise<unknown>
  /** The address of the record itself. Going there does not leave the form. */
  ownPath: () => string
}

/** Saves shortly after typing stops, one save at a time, and before the user leaves the page. */
export function useAutosave({ content, isDirty, isPending, hasConflict, save, ownPath }: Options) {
  const isLeaving = ref(false)
  let timer: ReturnType<typeof setTimeout> | undefined
  let running: Promise<unknown> | undefined
  let attempted: string | undefined

  async function saveNow() {
    clearTimeout(timer)
    // One at a time. When it ends, the watcher below looks for what was typed meanwhile.
    if (isPending.value) {
      return
    }
    attempted = content.value
    running = save()
    await running
  }

  /** Waits for a save that is running, and then saves what was typed since. */
  async function saveRest() {
    await running
    if (isDirty.value && !hasConflict.value) {
      await saveNow()
    }
  }

  function saveSoon() {
    clearTimeout(timer)
    timer = setTimeout(() => {
      // After a conflict every save would be refused, until the user loads the newer version.
      if (isDirty.value && !hasConflict.value) {
        saveNow()
      }
    }, AUTOSAVE_DELAY_MS)
  }

  watch(content, saveSoon)
  watch(isPending, (pending) => {
    // The same content again would only fail again, so that waits for a change or for the Save button.
    if (!pending && content.value !== attempted) {
      saveSoon()
    }
  })

  const removeGuard = useRouter().beforeEach(async (to, from) => {
    if (to.path === from.path || to.path === ownPath()) {
      return
    }
    isLeaving.value = true
    await saveRest()
    if (isDirty.value && !window.confirm('The last changes are not saved. Leave the page without them?')) {
      isLeaving.value = false
      return false
    }
  })

  // A closing tab cannot wait for a save, so the browser asks the user to stay.
  function warnBeforeClosing(event: BeforeUnloadEvent) {
    if (isDirty.value) {
      event.preventDefault()
    }
  }

  onMounted(() => window.addEventListener('beforeunload', warnBeforeClosing))
  onBeforeUnmount(() => {
    clearTimeout(timer)
    removeGuard()
    window.removeEventListener('beforeunload', warnBeforeClosing)
  })

  return { isLeaving, saveNow, saveRest }
}
