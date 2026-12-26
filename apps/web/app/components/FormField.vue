<script setup lang="ts">
const { name, errors, hint, type = 'text' } = defineProps<{
  name: string
  label: string
  type?: 'text' | 'password' | 'tel' | 'email' | 'number' | 'date' | 'select' | 'checkbox' | 'textarea'
  options?: { value: string, label: string }[]
  errors?: string[]
  hint?: string
  required?: boolean
  maxlength?: number
  inputmode?: 'decimal'
  autocomplete?: string
  // The ID of a datalist with suggestions.
  list?: string
  // A date is text, as YYYY-MM-DD.
  min?: number | string
  max?: number
  step?: number
}>()

const model = defineModel<string | number | boolean | null>({ required: true })

// The same type as model, but limited to what a text input and a select can show.
const textModel = computed({
  get: () => typeof model.value === 'boolean' ? null : model.value,
  set: (value) => { model.value = value },
})

const isChecked = computed({
  get: () => model.value === true,
  set: (value) => { model.value = value },
})

const describedBy = computed(() => {
  if (errors) {
    return `${name}-error`
  }
  return hint && `${name}-hint`
})
</script>

<template>
  <div :class="['field', { 'is-checkbox': type === 'checkbox' }]">
    <label :for="name">{{ label }}</label>
    <select
      v-if="type === 'select'"
      :id="name"
      v-model="textModel"
      :required="required"
      :aria-invalid="errors ? true : undefined"
      :aria-describedby="describedBy"
    >
      <option :value="null">
        {{ required ? 'Choose one' : 'None' }}
      </option>
      <option
        v-for="option in options"
        :key="option.value"
        :value="option.value"
      >
        {{ option.label }}
      </option>
    </select>
    <input
      v-else-if="type === 'checkbox'"
      :id="name"
      v-model="isChecked"
      type="checkbox"
      :aria-invalid="errors ? true : undefined"
      :aria-describedby="describedBy"
    >
    <textarea
      v-else-if="type === 'textarea'"
      :id="name"
      v-model="textModel"
      rows="4"
      :required="required"
      :maxlength="maxlength"
      :aria-invalid="errors ? true : undefined"
      :aria-describedby="describedBy"
    />
    <input
      v-else
      :id="name"
      v-model="textModel"
      :type="type"
      :required="required"
      :maxlength="maxlength"
      :inputmode="inputmode"
      :autocomplete="autocomplete"
      :list="list"
      :min="min"
      :max="max"
      :step="step"
      :aria-invalid="errors ? true : undefined"
      :aria-describedby="describedBy"
    >
    <span
      v-if="errors"
      :id="`${name}-error`"
      class="field-error"
    >{{ errors.join(' ') }}</span>
    <span
      v-else-if="hint"
      :id="`${name}-hint`"
      class="hint"
    >{{ hint }}</span>
  </div>
</template>

<style scoped>
.field {
  display: grid;
  gap: 0.25rem;
  margin-bottom: 1rem;
}

.is-checkbox {
  grid-template-columns: auto 1fr;
  align-items: center;
  gap: 0 0.75rem;
}

.is-checkbox label {
  display: flex;
  order: 1;
  align-items: center;
  min-height: 44px;
}

.is-checkbox span {
  order: 2;
  grid-column: 1 / -1;
}

label {
  font-weight: 600;
}

input,
select,
textarea {
  box-sizing: border-box;
  width: 100%;
  min-height: 44px;
  padding: 0 0.75rem;
  border: 1px solid #6b7280;
  border-radius: 0.375rem;
  background: #fff;
  font: inherit;
}

textarea {
  padding: 0.75rem;
}

input[type='checkbox'] {
  width: 1.5rem;
  min-height: 1.5rem;
  margin: 0;
}

input:focus-visible,
select:focus-visible,
textarea:focus-visible {
  outline: 2px solid #1d4ed8;
}

[aria-invalid='true'] {
  border-color: #b91c1c;
}

.hint {
  color: #4b5563;
}

.field-error {
  color: #b91c1c;
}
</style>
