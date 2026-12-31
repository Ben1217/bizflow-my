<script setup lang="ts">
import type { Invoice } from '~/composables/useInvoiceForm'

const { invoice } = defineProps<{ invoice: Invoice }>()

// The same as the server allows.
const LONGEST_REASON = 300

const paths = useCompanyPaths()
const { url, reason, lines, isDirty, errorsOf, fieldErrors, requestError, isPending, review, showRefusal } = useDebitNoteForm(invoice)

const formElement = useTemplateRef('formElement')
const alert = useTemplateRef('alert')
const reviewed = shallowRef<Awaited<ReturnType<typeof review>>>(null)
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
  reviewed.value = await review()
  if (!reviewed.value) {
    await focusFirstProblem()
  }
}

async function onRefused(errors: FieldErrors) {
  await showRefusal(errors)
  await focusFirstProblem()
}

async function onIssued(id: string) {
  isIssued.value = true
  useJustIssuedNote().value = id
  // Going back then leads to the invoice, and not to a form that could issue the same again.
  await navigateTo(`${paths.page}/debit-notes/${id}`, { replace: true })
}
</script>

<template>
  <form
    ref="formElement"
    @submit.prevent="startReview"
  >
    <p>
      Enter what each line costs more, and leave the other lines empty. The tax is added with the rate of the line. The stock
      does not change.
    </p>
    <div class="fields">
      <FormField
        v-for="(line, index) in lines"
        :key="line.position"
        v-model="lines[index]!.amount"
        :name="`line-${line.position}-amount`"
        :label="`${line.position}. ${line.description}: amount to add before tax (RM)`"
        inputmode="decimal"
        :errors="errorsOf(line)"
      />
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
        {{ isPending ? 'Checking…' : 'Review debit note' }}
      </button>
      <NuxtLink
        :to="`${paths.page}/invoices/${invoice.id}`"
        class="link"
      >
        Back to the invoice
      </NuxtLink>
    </div>
  </form>
  <IssueNoteDialog
    v-if="reviewed"
    noun="debit note"
    final-label="Total debited"
    :url="url"
    :invoice="invoice"
    :reviewed="reviewed"
    :issue-key="issueKey"
    @issued="onIssued"
    @refused="onRefused"
    @close="reviewed = null"
  />
</template>

<style scoped src="~/assets/list-page.css"></style>

<style scoped>
form {
  max-width: 60rem;
}

.fields {
  max-width: 36rem;
  overflow-wrap: anywhere;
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
