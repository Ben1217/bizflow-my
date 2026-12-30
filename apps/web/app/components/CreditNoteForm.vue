<script setup lang="ts">
import type { CreditNote } from '~/composables/useCreditNote'
import type { ReviewedCreditNote } from '~/composables/useCreditNoteForm'
import type { Invoice } from '~/composables/useInvoiceForm'

const { invoice } = defineProps<{ invoice: Invoice }>()

// The same as the server allows.
const LONGEST_REASON = 300

const paths = useCompanyPaths()
const {
  url, reason, lines, limitOf, hasGoods, isDirty, errorsOf, fieldErrors, requestError, isPending, review, showRefusal,
} = useCreditNoteForm(invoice)

const formElement = useTemplateRef('formElement')
const alert = useTemplateRef('alert')
const reviewed = shallowRef<ReviewedCreditNote>()
const isIssued = ref(false)
useLeaveGuard(computed(() => isDirty.value && !isIssued.value))

// Kept for the whole form, so that trying again after a lost answer cannot issue a second note.
const issueKey = crypto.randomUUID()

const message = computed(() => fieldErrors.value.lines?.join(' ') ?? requestError.value)

async function focusFirstProblem() {
  await nextTick()
  const marked = formElement.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  ;(marked ?? alert.value)?.focus()
}

async function startReview() {
  // The button is not really disabled meanwhile, because the browser would take the focus away.
  if (isPending.value) {
    return
  }
  reviewed.value = await review() ?? undefined
  if (!reviewed.value) {
    await focusFirstProblem()
  }
}

async function onRefused(errors: FieldErrors) {
  await showRefusal(errors)
  await focusFirstProblem()
}

async function onIssued(note: CreditNote) {
  isIssued.value = true
  useJustIssuedNote().value = note.id
  // Going back then leads to the invoice, and not to a form that could issue the same again.
  await navigateTo(`${paths.page}/credit-notes/${note.id}`, { replace: true })
}
</script>

<template>
  <form
    ref="formElement"
    @submit.prevent="startReview"
  >
    <CreditNoteLineFields
      v-for="(line, index) in lines"
      :key="line.position"
      v-model="lines[index]!"
      :limit="limitOf(line)"
      :asks-about-goods="hasGoods(line)"
      :errors="{
        quantity: errorsOf(line, 'quantity'), amount: errorsOf(line, 'amount'), goods_returned: errorsOf(line, 'goods_returned'),
      }"
    />
    <div class="reason">
      <FormField
        v-model="reason"
        name="reason"
        label="Reason"
        type="textarea"
        required
        :maxlength="LONGEST_REASON"
        :hint="`${reason.length} of ${LONGEST_REASON} characters.`"
        :errors="fieldErrors.reason"
      />
    </div>
    <p
      v-if="message"
      ref="alert"
      role="alert"
      tabindex="-1"
      class="error"
    >
      {{ message }}
    </p>
    <div class="actions">
      <button
        type="submit"
        :aria-disabled="isPending"
      >
        {{ isPending ? 'Checking…' : 'Review credit note' }}
      </button>
      <NuxtLink
        :to="`${paths.page}/invoices/${invoice.id}`"
        class="link"
      >
        Back to the invoice
      </NuxtLink>
    </div>
  </form>
  <IssueCreditNoteDialog
    v-if="reviewed"
    :url="`${url}/credit-notes`"
    :invoice="invoice"
    :credit-note="reviewed"
    :issue-key="issueKey"
    @issued="onIssued"
    @refused="onRefused"
    @close="reviewed = undefined"
  />
</template>

<style scoped src="~/assets/list-page.css"></style>

<style scoped>
form {
  max-width: 60rem;
}

.reason {
  max-width: 36rem;
}

.error {
  color: #b91c1c;
}

.actions {
  flex-wrap: wrap;
}

[aria-disabled='true'] {
  color: #6b7280;
  cursor: default;
}
</style>
