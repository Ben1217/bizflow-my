import type { TaxRateFields } from '~/components/TaxRateForm.vue'
import type { FieldErrors } from '~/composables/useRecordRequests'

const EXEMPT_TAX_TYPE = 'E'

/**
 * An exempt rate, LHDN's tax type E, 0% and a reason always go together.
 * The server has the final say, with the same rules and messages in SaveTaxRateRequest.php.
 */
export function exemptionErrors(rate: TaxRateFields): FieldErrors {
  if (!rate.is_exempt) {
    return rate.tax_type_code === EXEMPT_TAX_TYPE
      ? { is_exempt: ['Tax type E (Tax exemption) must be marked as exempt.'] }
      : {}
  }

  return {
    ...(rate.tax_type_code !== EXEMPT_TAX_TYPE
      && { tax_type_code: ['An exempt tax rate must use tax type E (Tax exemption).'] }),
    // An empty percentage counts as 0 here, because the field itself is already required.
    ...(Number(rate.percentage) !== 0
      && { percentage: ['An exempt tax rate must be 0%.'] }),
    ...(!rate.exemption_reason?.trim()
      && { exemption_reason: ['An exempt tax rate needs a reason.'] }),
  }
}
