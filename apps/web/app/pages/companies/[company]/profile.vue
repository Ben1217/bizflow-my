<script setup lang="ts">
// Lengths match the server rules, which have the final say.
const fields = [
  { name: 'name', label: 'Company name', maxlength: 300, required: true },
  { name: 'tin', label: 'TIN', maxlength: 14 },
  { name: 'registration_number', label: 'Registration number', maxlength: 20, hint: 'For a MyKad, its 12 digits' },
  { name: 'sst_number', label: 'SST number', maxlength: 35 },
  { name: 'msic_code', label: 'MSIC code', maxlength: 5, hint: 'Five digits' },
  { name: 'address_line_1', label: 'Address line 1', maxlength: 150 },
  { name: 'address_line_2', label: 'Address line 2', maxlength: 150 },
  { name: 'address_line_3', label: 'Address line 3', maxlength: 150 },
  { name: 'postcode', label: 'Postcode', maxlength: 50 },
  { name: 'city', label: 'City', maxlength: 50 },
  { name: 'state', label: 'State', maxlength: 50 },
  { name: 'country_code', label: 'Country code', maxlength: 3, hint: 'Three capital letters, for example MYS' },
  { name: 'phone', label: 'Phone', maxlength: 20, type: 'tel' },
  { name: 'email', label: 'Email', maxlength: 320, type: 'email' },
] as const satisfies readonly {
  name: string
  label: string
  maxlength: number
  type?: string
  hint?: string
  required?: boolean
}[]

type FieldName = typeof fields[number]['name']
type Profile = Record<FieldName, string | null> & { registration_type: string, allow_negative_stock: boolean }
type FieldErrors = Partial<Record<keyof Profile, string[]>>

const HTTP_NOT_FOUND = 404
const HTTP_UNPROCESSABLE = 422

const route = useRoute()
const url = `/api/companies/${encodeURIComponent(String(route.params.company))}`

const { data, error, status, refresh } = useFetch<{ data: Profile }>(url)

const isLoading = computed(() => status.value === 'idle' || status.value === 'pending')
const form = ref<Profile>()
const fieldErrors = ref<FieldErrors>({})
const isSaving = ref(false)
const isSaved = ref(false)
const saveError = ref('')
const formElement = useTemplateRef('formElement')

function toForm(profile: Profile): Profile {
  return {
    ...Object.fromEntries(fields.map(({ name }) => [name, profile[name]])) as Record<FieldName, string | null>,
    registration_type: profile.registration_type,
    allow_negative_stock: profile.allow_negative_stock,
  }
}

watch(data, (loaded) => {
  form.value = loaded && toForm(loaded.data)
}, { immediate: true })

async function save() {
  isSaving.value = true
  isSaved.value = false
  saveError.value = ''
  fieldErrors.value = {}

  try {
    const response = await $fetch.raw<{ data: Profile, errors?: FieldErrors }>(url, {
      method: 'PUT',
      body: form.value,
      // A rejected field answers 422 with a body that says which one, so keep the body.
      ignoreResponseError: true,
    })

    if (response.ok && response._data) {
      form.value = toForm(response._data.data)
      isSaved.value = true
    }
    else if (response.status === HTTP_UNPROCESSABLE && response._data?.errors) {
      fieldErrors.value = response._data.errors
      saveError.value = 'The profile was not saved. Check the marked fields.'
    }
    else {
      saveError.value = 'The profile could not be saved. Try again.'
    }
  }
  catch {
    // Only a lost connection ends up here, and the message below is all the user can act on.
    saveError.value = 'The profile could not be saved. Check your connection and try again.'
  }
  finally {
    isSaving.value = false
  }

  await nextTick()
  formElement.value?.querySelector<HTMLInputElement>('[aria-invalid="true"]')?.focus()
}

function describedBy(name: FieldName, hint?: string) {
  if (fieldErrors.value[name]) {
    return `${name}-error`
  }
  return hint && `${name}-hint`
}

useSeoMeta({ title: 'Company profile - InvoiceDesk' })
</script>

<template>
  <section>
    <h1>Company profile</h1>
    <p
      v-if="isLoading"
      aria-live="polite"
    >
      Loading…
    </p>
    <p v-else-if="error?.status === HTTP_NOT_FOUND">
      Company not found.
    </p>
    <div v-else-if="error || !form">
      <p role="alert">
        The profile could not be loaded.
      </p>
      <button
        type="button"
        @click="refresh()"
      >
        Try again
      </button>
    </div>
    <form
      v-else
      ref="formElement"
      class="form"
      @submit.prevent="save"
    >
      <template
        v-for="field in fields"
        :key="field.name"
      >
        <FormField
          v-if="field.name === 'registration_number'"
          v-model="form.registration_type"
          name="registration_type"
          label="Registration type"
          type="select"
          :options="idTypes"
          required
          hint="Choose MyKad if you sell as a person without a registered business"
          :errors="fieldErrors.registration_type"
        />
        <div class="field">
          <label :for="field.name">{{ field.label }}</label>
          <input
            :id="field.name"
            v-model="form[field.name]"
            :type="'type' in field ? field.type : 'text'"
            :maxlength="field.maxlength"
            :required="'required' in field"
            :aria-invalid="fieldErrors[field.name] ? true : undefined"
            :aria-describedby="describedBy(field.name, 'hint' in field ? field.hint : undefined)"
          >
          <span
            v-if="fieldErrors[field.name]"
            :id="`${field.name}-error`"
            class="field-error"
          >{{ fieldErrors[field.name]?.join(' ') }}</span>
          <span
            v-else-if="'hint' in field"
            :id="`${field.name}-hint`"
            class="hint"
          >{{ field.hint }}</span>
        </div>
      </template>
      <FormField
        v-model="form.allow_negative_stock"
        name="allow_negative_stock"
        label="Allow negative stock"
        type="checkbox"
        hint="Lets you sell or write off more than the stock level shows"
        :errors="fieldErrors.allow_negative_stock"
      />
      <button
        type="submit"
        :disabled="isSaving"
      >
        {{ isSaving ? 'Saving…' : 'Save' }}
      </button>
      <p role="status">
        {{ isSaved ? 'Profile saved.' : '' }}
      </p>
      <p
        v-if="saveError"
        role="alert"
        class="field-error"
      >
        {{ saveError }}
      </p>
    </form>
  </section>
</template>

<style scoped>
.form {
  max-width: 36rem;
}

.field {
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

input[aria-invalid='true'] {
  border-color: #b91c1c;
}

.hint {
  color: #4b5563;
}

.field-error {
  color: #b91c1c;
}

button {
  min-height: 44px;
  padding: 0 1rem;
  font: inherit;
}
</style>
