<?php

namespace App\MyInvois;

use App\Enums\IdType;
use App\Enums\SubmissionStatus;
use App\Enums\TaxType;
use App\Invoicing\TaxSubtotal;
use App\Models\Note;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use Carbon\CarbonInterface;
use LogicException;

/**
 * Writes an issued invoice, credit note or debit note as the JSON that LHDN accepts, from the details that were copied when
 * it was issued. A note is an "Invoice" there too, with another type code and a reference to the original:
 * https://sdk.myinvois.hasil.gov.my/documents/invoice-v1-0/ (read 2026-12-26)
 * https://sdk.myinvois.hasil.gov.my/documents/credit-v1-0/ (read 2026-12-30)
 * https://sdk.myinvois.hasil.gov.my/documents/debit-v1-0/ (read 2026-12-30)
 *
 * MissingInvoiceDetails makes sure before issuing that everything here is present.
 */
class InvoiceDocument
{
    // Version 1.1 is the same with a digital signature, which needs a certificate of the company.
    private const VERSION = '1.0';

    private const CURRENCY = 'MYR';

    private const NOT_APPLICABLE = 'NA';

    private const LONGEST_REASON = 300;

    // LHDN accepts 300 KB for each document: https://sdk.myinvois.hasil.gov.my/einvoicingapi/02-submit-documents/
    private const MOST_BYTES = 300_000;

    private const NAMESPACES = [
        '_D' => 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2',
        '_A' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2',
        '_B' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
    ];

    // LHDN's values for a buyer who gives no details, as in its sample of a consolidated invoice.
    private const GENERAL_PUBLIC_NAME = 'General Public';

    private const NO_STATE = '17';

    /**
     * @param  string  $document  as toJson() wrote it
     */
    public static function isTooLarge(string $document): bool
    {
        return strlen($document) > self::MOST_BYTES;
    }

    /**
     * @param  CarbonInterface  $issuedAt  LHDN refuses a moment that is long ago or still to come
     */
    public function toJson(SalesDocument $invoice, CarbonInterface $issuedAt): string
    {
        $company = $invoice->company_snapshot;
        $customer = $invoice->customer_snapshot;
        if ($company === null || $customer === null) {
            throw new LogicException("Invoice {$invoice->id} is not issued, so it cannot be sent to LHDN.");
        }

        $moment = $issuedAt->toImmutable()->utc();
        $document = [
            'ID' => $this->value($invoice->number),
            'IssueDate' => $this->value($moment->format('Y-m-d')),
            'IssueTime' => $this->value($moment->format('H:i:s\Z')),
            'InvoiceTypeCode' => $this->value($invoice->type->lhdnCode(), ['listVersionID' => self::VERSION]),
            'DocumentCurrencyCode' => $this->value(self::CURRENCY),
            ...($invoice instanceof Note ? ['BillingReference' => $this->original($invoice)] : []),
            'AccountingSupplierParty' => [['Party' => [$this->supplier($company)]]],
            'AccountingCustomerParty' => [['Party' => [
                $customer['is_general_public'] ? $this->generalPublic() : $this->buyer($customer),
            ]]],
            ...$this->unlessBlank('PaymentTerms', $invoice->payment_terms, fn (string $terms): array => [['Note' => $this->value($terms)]]),
            'TaxTotal' => [$this->taxTotal($invoice)],
            'LegalMonetaryTotal' => [$this->totals($invoice)],
            'InvoiceLine' => $invoice->lines->values()->map($this->line(...))->all(),
        ];

        return json_encode(
            [...self::NAMESPACES, 'Invoice' => [$document]],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * LHDN needs both its own ID of the original invoice and our number.
     *
     * @return list<array<string, mixed>>
     */
    private function original(Note $note): array
    {
        $uuid = $note->invoice?->submissions->firstWhere('status', SubmissionStatus::Accepted)->document_uuid
            ?? throw new LogicException("LHDN does not have the invoice of note {$note->id}.");

        return [['InvoiceDocumentReference' => [[
            'ID' => $this->value($note->invoice->number),
            'UUID' => $this->value($uuid),
        ]]]];
    }

    /**
     * @param  array<string, mixed>  $company
     * @return array<string, mixed>
     */
    private function supplier(array $company): array
    {
        $activity = MsicCodes::descriptionOf($company['msic_code'])
            ?? throw new LogicException("LHDN has no MSIC code {$company['msic_code']}.");

        return [
            'IndustryClassificationCode' => $this->value($company['msic_code'], ['name' => $activity]),
            ...$this->party($company, IdType::ofSeller($company)->value, $company['registration_number']),
        ];
    }

    /**
     * @param  array<string, mixed>  $customer
     * @return array<string, mixed>
     */
    private function buyer(array $customer): array
    {
        return $this->party($customer, $customer['id_type'], $customer['id_value']);
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function party(array $details, string $idType, string $id): array
    {
        $lines = array_filter([$details['address_line_1'], $details['address_line_2'], $details['address_line_3']], filled(...));

        return [
            'PartyIdentification' => $this->identifiers($details['tin'], $idType, $id, $details['sst_number']),
            'PostalAddress' => [[
                'CityName' => $this->value($details['city']),
                ...$this->unlessBlank('PostalZone', $details['postcode'], $this->value(...)),
                'CountrySubentityCode' => $this->value($this->state($details)),
                'AddressLine' => array_map(fn (string $line): array => ['Line' => $this->value($line)], array_values($lines)),
                'Country' => $this->country($details['country_code']),
            ]],
            'PartyLegalEntity' => [['RegistrationName' => $this->value($details['name'])]],
            'Contact' => [[
                'Telephone' => $this->value(PhoneNumber::format($details['phone'], $details['country_code'])),
                ...$this->unlessBlank('ElectronicMail', $details['email'], $this->value(...)),
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function generalPublic(): array
    {
        return [
            'PartyIdentification' => $this->identifiers(
                GeneralTin::GeneralPublic->value, IdType::BusinessRegistration->value, self::NOT_APPLICABLE, null,
            ),
            'PostalAddress' => [[
                // LHDN's sample leaves it empty, but its server then refuses the invoice with CF340.
                'CityName' => $this->value(self::NOT_APPLICABLE),
                'CountrySubentityCode' => $this->value(self::NO_STATE),
                'AddressLine' => [['Line' => $this->value(self::NOT_APPLICABLE)]],
                'Country' => $this->country(MalaysianState::COUNTRY),
            ]],
            'PartyLegalEntity' => [['RegistrationName' => $this->value(self::GENERAL_PUBLIC_NAME)]],
            'Contact' => [['Telephone' => $this->value(self::NOT_APPLICABLE)]],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function identifiers(string $tin, string $idType, string $id, ?string $sstNumber): array
    {
        $numbers = [
            'TIN' => $tin,
            $idType => $id,
            'SST' => blank($sstNumber) ? self::NOT_APPLICABLE : $sstNumber,
            // For tourism tax, which only hotels and travel websites register for.
            'TTX' => self::NOT_APPLICABLE,
        ];

        return array_map(
            fn (string $scheme, string $number): array => ['ID' => $this->value($number, ['schemeID' => $scheme])],
            array_keys($numbers),
            $numbers,
        );
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function state(array $details): string
    {
        if ($details['country_code'] !== MalaysianState::COUNTRY) {
            return $details['state'];
        }

        return MalaysianState::codeOf($details['state'])
            ?? throw new LogicException('LHDN has no code for the state of this address.');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function country(string $code): array
    {
        return [['IdentificationCode' => $this->value($code, ['listID' => 'ISO3166-1', 'listAgencyID' => '6'])]];
    }

    /**
     * @return array<string, mixed>
     */
    private function taxTotal(SalesDocument $invoice): array
    {
        // LHDN has room for one reason, and the lines keep their own.
        $reasons = $invoice->lines->pluck('tax_exemption_reason')->filter()->unique()->implode(', ');

        return [
            'TaxAmount' => $this->money($invoice->total_tax),
            'TaxSubtotal' => array_map(fn (TaxSubtotal $subtotal): array => [
                'TaxableAmount' => $this->money((string) $subtotal->taxable),
                'TaxAmount' => $this->money((string) $subtotal->tax),
                'TaxCategory' => $this->taxCategory($subtotal->taxType, mb_substr($reasons, 0, self::LONGEST_REASON)),
            ], $invoice->taxSubtotals()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function totals(SalesDocument $invoice): array
    {
        return [
            'LineExtensionAmount' => $this->money($invoice->total_excluding_tax),
            'TaxExclusiveAmount' => $this->money($invoice->total_excluding_tax),
            'TaxInclusiveAmount' => $this->money($invoice->total_including_tax),
            'PayableRoundingAmount' => $this->money($invoice->rounding),
            'PayableAmount' => $this->money($invoice->total_payable),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function line(SalesDocumentLine $line, int $index): array
    {
        $taxType = $line->tax_type_code ?? throw new LogicException("Line {$line->id} has no tax type.");
        $isExempt = $taxType === TaxType::Exempt;

        return [
            'ID' => $this->value((string) ($index + 1)),
            'InvoicedQuantity' => $this->value(
                $this->number($line->quantity),
                blank($line->unit_code) ? [] : ['unitCode' => $line->unit_code],
            ),
            'LineExtensionAmount' => $this->money($line->taxable),
            ...$this->discount($line),
            'TaxTotal' => [[
                'TaxAmount' => $this->money($line->tax),
                'TaxSubtotal' => [[
                    'TaxableAmount' => $this->money($line->taxable),
                    'TaxAmount' => $this->money($line->tax),
                    ...($isExempt ? [] : ['Percent' => $this->value($this->number($line->tax_percentage ?? '0'))]),
                    'TaxCategory' => $this->taxCategory($taxType, (string) $line->tax_exemption_reason),
                ]],
            ]],
            'Item' => [[
                'CommodityClassification' => [[
                    'ItemClassificationCode' => $this->value($line->classification_code, ['listID' => 'CLASS']),
                ]],
                'Description' => $this->value($line->description),
            ]],
            'Price' => [['PriceAmount' => $this->money($line->unit_price)]],
            'ItemPriceExtension' => [['Amount' => $this->money($line->gross)]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function discount(SalesDocumentLine $line): array
    {
        if (bccomp($line->discount, '0', 2) === 0) {
            return [];
        }

        return ['AllowanceCharge' => [[
            'ChargeIndicator' => $this->value(false),
            'AllowanceChargeReason' => $this->value('Discount'),
            'Amount' => $this->money($line->discount),
        ]]];
    }

    /**
     * @param  string  $exemptionReason  used only for an exemption
     * @return list<array<string, mixed>>
     */
    private function taxCategory(TaxType $taxType, string $exemptionReason): array
    {
        return [[
            'ID' => $this->value($taxType->value),
            ...($taxType === TaxType::Exempt ? ['TaxExemptionReason' => $this->value($exemptionReason)] : []),
            'TaxScheme' => [['ID' => $this->value('OTH', ['schemeID' => 'UN/ECE 5153', 'schemeAgencyID' => '6'])]],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private function unlessBlank(string $name, ?string $text, callable $write): array
    {
        return blank($text) ? [] : [$name => $write($text)];
    }

    /**
     * @param  numeric-string  $amount
     * @return list<array<string, mixed>>
     */
    private function money(string $amount): array
    {
        return $this->value($this->number($amount), ['currencyID' => self::CURRENCY]);
    }

    /**
     * JSON has only one kind of number, and PHP writes it from a float. That is exact here, because the columns hold
     * at most 15 digits, and nothing is calculated with it.
     *
     * @param  numeric-string  $amount
     */
    private function number(string $amount): float
    {
        return (float) $amount;
    }

    /**
     * LHDN's JSON puts every value in a list, under the name "_".
     *
     * @param  array<string, string>  $attributes
     * @return list<array<string, mixed>>
     */
    private function value(string|float|bool|null $value, array $attributes = []): array
    {
        return [['_' => $value, ...$attributes]];
    }
}
