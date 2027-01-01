<script setup lang="ts" generic="AnyNote extends Note">
import type { Note, NoteNoun } from '~/composables/useNote'

const { noun, note } = defineProps<{
  noun: NoteNoun
  note: AnyNote
  linesHeading: string
  finalLabel: string
  // Whether cancelling takes goods out of the stock again.
  takesStock?: boolean
}>()
const emit = defineEmits<{ updated: [note: AnyNote], sent: [] }>()

// The columns that only one kind of note has.
defineSlots<{ headings?: () => unknown, cells?: (props: { line: AnyNote['lines'][number] }) => unknown }>()

const paths = useCompanyPaths()
const heading = useTemplateRef('heading')
const isCancelling = ref(false)
const message = ref('')

const canCancel = computed(() => ['not_sent', 'rejected', 'invalid', 'valid'].includes(note.status) && !note.is_too_late_to_cancel)
const pdfUrl = computed(() => `${paths.api}/${documentFolder(noun)}/${encodeURIComponent(note.id)}/pdf`)
const pdfHint = computed(() => qrCodeHint(noun, note.status, note.lhdn))
const newNoteUrl = computed(() => ({ path: `${paths.page}/${documentFolder(noun)}/new`, query: { invoice: note.invoice.id } }))

// Makes up for a note that can no longer be cancelled.
const reversal = computed(() =>
  `issue a ${noun === 'credit note' ? 'debit note' : 'credit note'} for the same amount against the original invoice, ${note.invoice.number}`)

const explanation = computed(() => {
  switch (note.status) {
    case 'not_sent':
      return 'It can be cancelled in this app, because LHDN does not have it yet.'
    case 'rejected':
    case 'invalid':
      return `LHDN has no valid copy of this ${noun}, so it is cancelled only in this app.`
    case 'valid':
      break
    default:
      return `This ${noun} cannot be cancelled now, because LHDN may be receiving or checking it.`
  }
  if (note.is_too_late_to_cancel) {
    return `LHDN allowed cancelling this ${noun} until ${formatDateTime(note.cancellable_until ?? '')}. To reverse it, ${reversal.value}.`
  }
  return note.cancellable_until
    ? `LHDN allows cancelling this ${noun} until ${formatDateTime(note.cancellable_until)}.`
    : `LHDN allows cancelling only for 72 hours after it found the ${noun} valid.`
})

async function onCancelled(changed: AnyNote) {
  emit('updated', changed)
  message.value = `The ${noun} was cancelled.`
  // The button that opened the dialog is gone, and the browser would lose the focus with it.
  await nextTick()
  heading.value?.focus()
}
</script>

<template>
  <p
    v-if="isRefusedNote(note.status)"
    class="refused"
  >
    <strong>Needs attention:</strong> LHDN refused this {{ noun }}, but it still counts on invoice {{ note.invoice.number }}.
    Cancel it below, and then issue a new {{ noun }}.
  </p>
  <!-- Not a NuxtLink, because the server answers with a file and not with a page. -->
  <a
    :href="pdfUrl"
    class="link"
  >Download PDF</a>
  <p v-if="pdfHint">
    {{ pdfHint }}
  </p>
  <dl class="details">
    <div>
      <dt>Status</dt>
      <dd><strong>{{ noteStatusLabel(note.status) }}</strong></dd>
    </div>
    <div>
      <dt>For invoice</dt>
      <dd>
        <NuxtLink
          :to="`${paths.page}/invoices/${note.invoice.id}`"
          class="link"
        >
          {{ note.invoice.number }}
        </NuxtLink>
      </dd>
    </div>
    <div>
      <dt>Issue date</dt>
      <dd>{{ formatDate(note.issue_date) }}</dd>
    </div>
  </dl>

  <InvoiceSubmission
    :noun="noun"
    :invoice="note"
    :submission="note.lhdn"
    @updated="changed => emit('updated', changed)"
    @sent="emit('sent')"
  />

  <h2>Reason</h2>
  <p class="reason">
    {{ note.reason }}
  </p>

  <div class="parties">
    <InvoiceParty
      heading="Seller"
      :party="note.seller"
    />
    <InvoiceParty
      heading="Buyer"
      :party="note.buyer"
    />
  </div>

  <section>
    <h2 id="lines-heading">
      {{ linesHeading }}
    </h2>
    <!-- Can get the focus, so that the arrow keys can scroll it on a small screen. -->
    <div
      class="table-frame"
      role="region"
      aria-labelledby="lines-heading"
      tabindex="0"
    >
      <table>
        <thead>
          <tr>
            <th scope="col">
              Invoice line
            </th>
            <th scope="col">
              Description
            </th>
            <slot name="headings" />
            <th
              scope="col"
              class="number"
            >
              Before tax (RM)
            </th>
            <th scope="col">
              Tax rate
            </th>
            <th
              scope="col"
              class="number"
            >
              Tax (RM)
            </th>
            <th
              scope="col"
              class="number"
            >
              Total (RM)
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="line in note.lines"
            :key="line.original_line"
          >
            <td>{{ line.original_line }}</td>
            <th
              scope="row"
              class="description"
            >
              {{ line.description }}
            </th>
            <slot
              name="cells"
              :line="line"
            />
            <td class="amount number">
              {{ formatMoney(line.taxable) }}
            </td>
            <td>{{ line.tax_name }}</td>
            <td class="amount number">
              {{ formatMoney(line.tax) }}
            </td>
            <td class="amount number">
              {{ formatMoney(line.total) }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <section>
    <h2>Total</h2>
    <InvoiceTotals
      :totals="note"
      :final-label="finalLabel"
      :shows-rounding="Number(note.rounding) !== 0"
    />
  </section>

  <section aria-labelledby="note-cancellation-heading">
    <h2
      id="note-cancellation-heading"
      ref="heading"
      tabindex="-1"
    >
      Cancellation
    </h2>
    <p role="status">
      {{ message }}
    </p>
    <template v-if="note.cancelled_at">
      <p>This {{ noun }} was cancelled on {{ formatDateTime(note.cancelled_at) }}, so it no longer counts.</p>
      <p
        v-if="note.cancel_reason"
        class="reason"
      >
        Reason: {{ note.cancel_reason }}
      </p>
      <p v-if="note.invoice.status === 'valid'">
        <NuxtLink
          :to="newNoteUrl"
          class="link"
        >
          Create a new {{ noun }}
        </NuxtLink>
      </p>
    </template>
    <template v-else>
      <UnclearCancellation
        v-if="note.cancel_requested_at"
        subject="note"
        :requested-at="note.cancel_requested_at"
        :until="note.cancellable_until"
        :is-too-late="note.is_too_late_to_cancel"
        :remedy="`${reversal}, to reverse it`"
        :outcome="note.cancel_outcome"
      />
      <p v-else-if="note.cancel_outcome?.type === 'not_cancelled'">
        LHDN did not cancel this {{ noun }}. A check on {{ formatDateTime(note.cancel_outcome.at) }} found that it is still valid.
      </p>
      <!-- Not after the deadline of an unclear cancellation, because the note may be cancelled and then nothing is needed. -->
      <p v-if="!note.cancel_requested_at || !note.is_too_late_to_cancel">
        {{ explanation }}
      </p>
      <button
        v-if="canCancel"
        type="button"
        @click="isCancelling = true"
      >
        Cancel {{ noun }}
      </button>
    </template>
    <CancelNoteDialog
      v-if="isCancelling"
      :noun="noun"
      :takes-stock="takesStock"
      :note="note"
      @cancelled="onCancelled"
      @reloaded="changed => emit('updated', changed)"
      @close="isCancelling = false"
    />
  </section>
</template>

<style scoped src="~/assets/list-page.css"></style>

<style scoped>
.details {
  max-width: 28rem;
}

.details > div {
  display: flex;
  gap: 1rem;
  align-items: center;
  justify-content: space-between;
  padding: 0.25rem 0;
}

.details dd {
  margin: 0;
  text-align: right;
  overflow-wrap: anywhere;
}

/* The same colour as what needs attention at LHDN. */
.refused {
  color: #92400e;
}

/* Keeps the line breaks that the user typed. */
.reason {
  white-space: pre-line;
  overflow-wrap: anywhere;
}

.parties {
  display: grid;
  gap: 0 2rem;
}

.description {
  min-width: 12rem;
}

tbody th {
  font-weight: inherit;
}

.number {
  text-align: right;
}

@media (min-width: 768px) {
  .parties {
    grid-template-columns: 1fr 1fr;
  }
}
</style>
