<?php

namespace App\Invoicing;

use App\Enums\TaxType;
use App\Models\Company;
use App\Models\Customer;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use Illuminate\Database\Eloquent\Model;

/**
 * Lists everything that a draft still needs before it can be issued. These are the fields that LHDN requires:
 * https://sdk.myinvois.hasil.gov.my/documents/invoice-v1-1/ (read 2026-12-26)
 *
 * The SST number is not in the list, because only a registered business has one.
 */
class MissingInvoiceDetails
{
    private const ADDRESS_AND_PHONE = [
        'address_line_1' => 'address line 1',
        'city' => 'the city',
        'state' => 'the state',
        'country_code' => 'the country code',
        'phone' => 'the phone',
    ];

    private const COMPANY_FIELDS = [
        'tin' => 'the TIN',
        'registration_number' => 'the registration number',
        'msic_code' => 'the MSIC code',
        ...self::ADDRESS_AND_PHONE,
    ];

    private const CUSTOMER_FIELDS = [
        'tin' => 'the TIN',
        'id_type' => 'the ID type',
        'id_value' => 'the ID value',
        ...self::ADDRESS_AND_PHONE,
    ];

    /**
     * @param  string  $issueDate  as YYYY-MM-DD
     * @return array<string, string> a message for the user by field, empty when nothing is missing
     */
    public function handle(SalesDocument $draft, Company $company, string $issueDate): array
    {
        return [
            ...$this->emptyFields($company, 'company', 'your company', self::COMPANY_FIELDS),
            ...$this->ofCustomer($draft->customer),
            ...$this->ofDueDate($draft, $issueDate),
            ...$this->ofLines($draft),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function ofCustomer(?Customer $customer): array
    {
        if ($customer === null) {
            return ['customer_id' => 'Choose a customer.'];
        }

        // LHDN has fixed values for a buyer who gives no details.
        return $customer->is_general_public
            ? []
            : $this->emptyFields($customer, 'customer', 'the customer', self::CUSTOMER_FIELDS);
    }

    /**
     * @return array<string, string>
     */
    private function ofDueDate(SalesDocument $draft, string $issueDate): array
    {
        $isTooEarly = $draft->due_date !== null && $draft->due_date->toDateString() < $issueDate;

        return $isTooEarly ? ['due_date' => 'The due date is before the issue date, which is today.'] : [];
    }

    /**
     * @return array<string, string>
     */
    private function ofLines(SalesDocument $draft): array
    {
        if ($draft->lines->isEmpty()) {
            return ['lines' => 'Add at least one line.'];
        }

        $messages = [];
        foreach ($draft->lines->values() as $index => $line) {
            foreach ($this->problemsOf($line) as $field => $problem) {
                $messages["lines.{$index}.{$field}"] = 'Line '.($index + 1).": {$problem}";
            }
        }

        return $messages;
    }

    /**
     * @return array<string, string>
     */
    private function problemsOf(SalesDocumentLine $line): array
    {
        $lacksReason = $line->tax_type_code === TaxType::Exempt && blank($line->tax_exemption_reason);

        return array_filter([
            'description' => blank($line->description) ? 'add a description.' : null,
            'classification_code' => blank($line->classification_code) ? 'choose a classification.' : null,
            // Drafts from before the codes were checked can still have another one.
            'unit_code' => blank($line->unit_code) || UnitCodes::has($line->unit_code) ? null : UnitCodes::HELP,
            'tax_rate_id' => match (true) {
                $line->tax_type_code === null => 'choose a tax rate.',
                $lacksReason => 'choose a tax rate that has a reason for the exemption.',
                default => null,
            },
        ]);
    }

    /**
     * @param  array<string, string>  $fields  what the message calls each field
     * @return array<string, string>
     */
    private function emptyFields(Model $record, string $prefix, string $owner, array $fields): array
    {
        $messages = [];
        foreach ($fields as $field => $label) {
            if (blank($record->getAttribute($field))) {
                $messages["{$prefix}.{$field}"] = "Add {$label} of {$owner}.";
            }
        }

        return $messages;
    }
}
