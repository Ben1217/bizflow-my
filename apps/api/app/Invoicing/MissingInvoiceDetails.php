<?php

namespace App\Invoicing;

use App\Enums\TaxType;
use App\Enums\TinStatus;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use App\MyInvois\MalaysianState;
use App\MyInvois\MsicCodes;
use App\MyInvois\PhoneNumber;
use Illuminate\Database\Eloquent\Model;

/**
 * Lists everything that a draft still needs before it can be issued. These are the fields that LHDN requires:
 * https://sdk.myinvois.hasil.gov.my/documents/invoice-v1-1/ (read 2026-12-26)
 *
 * It also refuses details that LHDN is known to reject, because an issued invoice can only be corrected after that:
 * https://sdk.myinvois.hasil.gov.my/documentvalidationrules/code-validator-error/ (read 2026-12-26)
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
            ...$this->unknownMsicCode($company),
            ...$this->wrongFields($company, 'company', 'your company'),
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
            : [
                ...$this->emptyFields($customer, 'customer', 'the customer', self::CUSTOMER_FIELDS),
                ...$this->wrongFields($customer, 'customer', 'the customer'),
                ...$this->refusedTin($customer),
            ];
    }

    /**
     * A TIN that was not checked is only a warning, so that invoices go on while LHDN is down.
     *
     * @return array<string, string>
     */
    private function refusedTin(Customer $customer): array
    {
        return $customer->tin_status === TinStatus::Invalid && filled($customer->tin)
            ? ['customer.tin' => 'The TIN and the ID of the customer do not match the records of LHDN. Correct them and check the TIN again.']
            : [];
    }

    /**
     * @return array<string, string>
     */
    private function ofDueDate(SalesDocument $draft, string $issueDate): array
    {
        $isTooEarly = $draft->due_date !== null && $draft->due_date->toDateString() < $issueDate;

        return match (true) {
            ! $isTooEarly => [],
            // A corrected invoice keeps the date on which it was issued.
            $draft->number !== null => ['due_date' => "The due date is before the issue date of this invoice, {$issueDate}."],
            default => ['due_date' => 'The due date is before the issue date, which is today.'],
        };
    }

    /**
     * @return array<string, string>
     */
    private function ofLines(SalesDocument $draft): array
    {
        if ($draft->lines->isEmpty()) {
            return ['lines' => 'Add at least one line.'];
        }

        $isForGeneralPublic = $draft->customer?->is_general_public === true;
        $messages = [];
        foreach ($draft->lines->values() as $index => $line) {
            foreach ($this->problemsOf($line, $isForGeneralPublic) as $field => $problem) {
                $messages["lines.{$index}.{$field}"] = 'Line '.($index + 1).": {$problem}";
            }
        }

        return $messages;
    }

    /**
     * @return array<string, string>
     */
    private function problemsOf(SalesDocumentLine $line, bool $isForGeneralPublic): array
    {
        $lacksReason = $line->tax_type_code === TaxType::Exempt && blank($line->tax_exemption_reason);

        return array_filter([
            'description' => blank($line->description) ? 'add a description.' : null,
            'classification_code' => match (true) {
                // Otherwise LHDN finds the invoice invalid with ERR236 and CV317.
                $isForGeneralPublic && $line->classification_code !== Product::CONSOLIDATED => 'choose classification '.Product::CONSOLIDATED.' (Consolidated e-Invoice), because the customer is the general public.',
                blank($line->classification_code) => 'choose a classification.',
                default => null,
            },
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

    /**
     * @return array<string, string>
     */
    private function unknownMsicCode(Company $company): array
    {
        return blank($company->msic_code) || MsicCodes::descriptionOf($company->msic_code) !== null
            ? []
            : ['company.msic_code' => "The MSIC code of your company is not on LHDN's list."];
    }

    /**
     * Skips empty fields, which have their own message.
     *
     * @return array<string, string>
     */
    private function wrongFields(Company|Customer $record, string $prefix, string $owner): array
    {
        $state = (string) $record->state;
        $phone = (string) $record->phone;
        $isInMalaysia = $record->country_code === MalaysianState::COUNTRY;

        return array_filter([
            "{$prefix}.state" => match (true) {
                blank($state), blank($record->country_code) => null,
                $isInMalaysia && MalaysianState::codeOf($state) === null => "The state of {$owner} is not a state of Malaysia.",
                ! $isInMalaysia && MalaysianState::isCode($state) => "The state of {$owner} is the code of a Malaysian state, but the country is not MYS.",
                default => null,
            },
            "{$prefix}.phone" => blank($phone) || PhoneNumber::isValid($phone, $record->country_code)
                ? null
                : "The phone of {$owner} needs 8 to 20 digits.",
        ]);
    }
}
