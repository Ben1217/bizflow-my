<script setup lang="ts" generic="Item extends { id: string }">
// A text field that searches a list on the server while the user types, for lists too long for a select.
// It follows the combobox pattern: https://www.w3.org/WAI/ARIA/apg/patterns/combobox/
import type { Paged } from '~/composables/usePagedList'

const { name, url, optionLabel, chosenLabel, errors } = defineProps<{
  name: string
  label: string
  // Where to search. It must accept ?search= and answer with pages.
  url: string
  optionLabel: (item: Item) => string
  // What the field shows once the item is chosen.
  chosenLabel: (item: Item) => string
  emptyMessage: string
  errors?: string[]
}>()

const emit = defineEmits<{ pick: [item: Item] }>()

const DEBOUNCE_MS = 250
const MAX_LENGTH = 300

const id = defineModel<string | null>({ required: true })
// The label of the chosen item, because the ID alone says nothing to the user.
const chosenText = defineModel<string>('text', { required: true })

const typed = ref(chosenText.value)
const isOpen = ref(false)
const status = ref<'loading' | 'done' | 'failed'>('done')
const items = shallowRef<Item[]>([])
const activeIndex = ref(0)
const list = useTemplateRef('list')
let timer: ReturnType<typeof setTimeout> | undefined
let latestSearch = 0

const optionId = (index: number) => `${name}-option-${index}`
const activeOption = computed(() => isOpen.value && items.value.length > 0 ? optionId(activeIndex.value) : undefined)

watch(chosenText, (text) => {
  typed.value = text
})

async function search(text: string) {
  const thisSearch = ++latestSearch
  try {
    const found = await $fetch<Paged<Item>>(url, { query: { search: text || undefined } })
    // Answers can arrive in another order than the searches were sent.
    if (thisSearch === latestSearch) {
      items.value = found.data
      status.value = 'done'
    }
  }
  catch {
    if (thisSearch === latestSearch) {
      status.value = 'failed'
    }
  }
}

function open(text: string, delay = 0) {
  clearTimeout(timer)
  latestSearch++
  isOpen.value = true
  status.value = 'loading'
  // Emptied at once, so that Enter never picks a result of the search before.
  items.value = []
  activeIndex.value = 0
  timer = setTimeout(() => search(text), delay)
}

function close() {
  clearTimeout(timer)
  latestSearch++
  isOpen.value = false
  items.value = []
  typed.value = chosenText.value
}

function onInput() {
  if (typed.value === '') {
    id.value = null
    chosenText.value = ''
    close()
    return
  }
  open(typed.value, DEBOUNCE_MS)
}

function pick(item: Item) {
  id.value = item.id
  chosenText.value = chosenLabel(item)
  emit('pick', item)
  // The new label reaches the model only after this turn, and close() would bring the old one back.
  close()
  typed.value = chosenLabel(item)
}

async function move(step: number) {
  if (items.value.length === 0) {
    return
  }
  activeIndex.value = (activeIndex.value + step + items.value.length) % items.value.length
  await nextTick()
  list.value?.children[activeIndex.value]?.scrollIntoView({ block: 'nearest' })
}

function onKeydown(event: KeyboardEvent) {
  if (event.isComposing) {
    return
  }
  if (!isOpen.value) {
    if (event.key === 'ArrowDown') {
      event.preventDefault()
      open('')
    }
    return
  }

  const item = items.value[activeIndex.value]
  switch (event.key) {
    case 'ArrowDown':
    case 'ArrowUp':
      event.preventDefault()
      move(event.key === 'ArrowDown' ? 1 : -1)
      break
    case 'Enter':
      // Also without a result, because the user is choosing and not saving.
      event.preventDefault()
      if (item) {
        pick(item)
      }
      break
    case 'Escape':
      event.preventDefault()
      close()
      break
  }
}

onBeforeUnmount(close)
</script>

<template>
  <div class="picker">
    <label :for="name">{{ label }}</label>
    <input
      :id="name"
      v-model="typed"
      type="text"
      role="combobox"
      autocomplete="off"
      aria-autocomplete="list"
      :maxlength="MAX_LENGTH"
      :aria-expanded="isOpen"
      :aria-controls="`${name}-list`"
      :aria-activedescendant="activeOption"
      :aria-invalid="errors ? true : undefined"
      :aria-describedby="errors ? `${name}-error` : undefined"
      @input="onInput"
      @keydown="onKeydown"
      @blur="close"
    >
    <div
      v-show="isOpen"
      class="popup"
    >
      <ul
        :id="`${name}-list`"
        ref="list"
        role="listbox"
        :aria-label="label"
      >
        <!-- Pressing the mouse would move the focus out of the field, which closes the list. -->
        <li
          v-for="(item, index) in items"
          :id="optionId(index)"
          :key="item.id"
          role="option"
          :aria-selected="index === activeIndex"
          @mousedown.prevent
          @click="pick(item)"
        >
          {{ optionLabel(item) }}
        </li>
      </ul>
      <p
        role="status"
        class="message"
      >
        <template v-if="isOpen && status === 'loading'">
          Searching…
        </template>
        <template v-else-if="isOpen && status === 'failed'">
          The search failed. Type again to retry.
        </template>
        <template v-else-if="isOpen && items.length === 0">
          {{ emptyMessage }}
        </template>
      </p>
    </div>
    <span
      v-if="errors"
      :id="`${name}-error`"
      class="field-error"
    >{{ errors.join(' ') }}</span>
  </div>
</template>

<style scoped>
.picker {
  position: relative;
  display: grid;
  gap: 0.25rem;
  margin-bottom: 1rem;
}

label {
  font-weight: 600;
}

input {
  box-sizing: border-box;
  width: 100%;
  min-height: 44px;
  padding: 0 0.75rem;
  border: 1px solid #6b7280;
  border-radius: 0.375rem;
  background: #fff;
  font: inherit;
}

input:focus-visible {
  outline: 2px solid #1d4ed8;
}

[aria-invalid='true'] {
  border-color: #b91c1c;
}

.popup {
  position: absolute;
  top: 100%;
  z-index: 1;
  box-sizing: border-box;
  width: max(100%, 18rem);
  max-width: calc(100vw - 4rem);
  border: 1px solid #6b7280;
  border-radius: 0.375rem;
  background: #fff;
  box-shadow: 0 4px 12px rgb(0 0 0 / 15%);
}

ul {
  max-height: 16rem;
  margin: 0;
  padding: 0;
  overflow-y: auto;
  list-style: none;
}

li {
  display: flex;
  align-items: center;
  min-height: 44px;
  padding: 0 0.75rem;
  cursor: pointer;
  overflow-wrap: anywhere;
}

/* The bar on the left also shows the active option to people who cannot tell the colours apart. */
li[aria-selected='true'] {
  background: #dbeafe;
  box-shadow: inset 4px 0 #1d4ed8;
}

li:hover {
  background: #f3f4f6;
}

li[aria-selected='true']:hover {
  background: #dbeafe;
}

.message {
  margin: 0;
  padding: 0.75rem;
  color: #4b5563;
}

.message:empty {
  display: none;
}

.field-error {
  color: #b91c1c;
}
</style>
