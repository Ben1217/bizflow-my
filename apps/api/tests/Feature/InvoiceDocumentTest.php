<?php

use App\Models\Company;
use App\Models\SalesDocument;
use App\MyInvois\InvoiceDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->company = Company::factory()->create([...COMPANY_DETAILS, 'state' => 'Kuala Lumpur', 'phone' => '03-1234 5678']);
    $this->salesTax = taxRateIn($this->company, ['name' => 'Sales 10%', 'tax_type_code' => '01', 'percentage' => '10.00']);
    $this->exempt = fn (string $reason) => taxRateIn($this->company, [
        'name' => 'Exempt', 'tax_type_code' => 'E', 'is_exempt' => true, 'percentage' => '0.00', 'exemption_reason' => $reason,
    ]);
    $this->line = fn (array $changes = []): array => [
        'product_id' => null, 'description' => 'Cable', 'classification_code' => '022', 'unit_code' => 'MTR',
        'quantity' => '1', 'unit_price' => '10', 'discount' => '0', 'tax_rate_id' => $this->salesTax->id, ...$changes,
    ];
    $this->json = fn (SalesDocument $invoice): string => currentCompany()->runFor($this->company, fn (): string => app(InvoiceDocument::class)
        ->toJson($invoice->fresh(), Carbon::parse('2026-12-27 01:30:05', 'Asia/Kuala_Lumpur')));
    $this->document = fn (SalesDocument $invoice): array => json_decode(($this->json)($invoice), true, flags: JSON_THROW_ON_ERROR)['Invoice'][0];
});

/**
 * LHDN wraps every value in a list with one object.
 */
function valueAt(array $document, string $path): mixed
{
    return data_get($document, str_replace('.', '.0.', $path).'.0._');
}

function identifiers(array $document, string $party): array
{
    return array_map(
        fn (array $id): array => [$id['ID'][0]['schemeID'], $id['ID'][0]['_']],
        $document[$party][0]['Party'][0]['PartyIdentification'],
    );
}

test('writes the whole invoice the way LHDN describes it', function () {
    $invoice = issuedIn($this->company, changes: [
        'payment_terms' => '30 days',
        'notes' => 'Only for the customer',
        'round_to_five_sen' => true,
        'lines' => [($this->line)(['quantity' => '3', 'unit_price' => '19.9', 'discount' => '1.75'])],
    ]);
    $money = fn (int|float $amount): array => [['_' => $amount, 'currencyID' => 'MYR']];
    $text = fn (string $value): array => [['_' => $value]];
    $id = fn (string $scheme, string $value): array => ['ID' => [['_' => $value, 'schemeID' => $scheme]]];
    $malaysia = [['IdentificationCode' => [['_' => 'MYS', 'listID' => 'ISO3166-1', 'listAgencyID' => '6']]]];
    $category = [['ID' => $text('01'), 'TaxScheme' => [['ID' => [['_' => 'OTH', 'schemeID' => 'UN/ECE 5153', 'schemeAgencyID' => '6']]]]]];

    expect(json_decode(($this->json)($invoice), true))->toBe([
        '_D' => 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2',
        '_A' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2',
        '_B' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
        'Invoice' => [[
            'ID' => $text('INV-000001'),
            // Half past one at night in Malaysia is still the day before in UTC, which LHDN uses.
            'IssueDate' => $text('2026-12-26'),
            'IssueTime' => $text('17:30:05Z'),
            'InvoiceTypeCode' => [['_' => '01', 'listVersionID' => '1.0']],
            'DocumentCurrencyCode' => $text('MYR'),
            'AccountingSupplierParty' => [['Party' => [[
                'IndustryClassificationCode' => [['_' => '46510', 'name' => 'Wholesale of computer hardware, software and peripherals']],
                'PartyIdentification' => [$id('TIN', 'C2584563222'), $id('BRN', '202001234567'), $id('SST', 'NA'), $id('TTX', 'NA')],
                'PostalAddress' => [[
                    'CityName' => $text('Kuala Lumpur'), 'PostalZone' => $text('50480'), 'CountrySubentityCode' => $text('14'),
                    'AddressLine' => [['Line' => $text('Lot 66')]], 'Country' => $malaysia,
                ]],
                'PartyLegalEntity' => [['RegistrationName' => $text('Syarikat Contoh Sdn. Bhd.')]],
                'Contact' => [['Telephone' => $text('+60312345678')]],
            ]]]],
            'AccountingCustomerParty' => [['Party' => [[
                'PartyIdentification' => [$id('TIN', 'C2584563200'), $id('BRN', '201901234567'), $id('SST', 'NA'), $id('TTX', 'NA')],
                'PostalAddress' => [[
                    'CityName' => $text('Ipoh'), 'CountrySubentityCode' => $text('08'),
                    'AddressLine' => [['Line' => $text('12 Jalan Besar')]], 'Country' => $malaysia,
                ]],
                'PartyLegalEntity' => [['RegistrationName' => $text('Kedai Maju')]],
                'Contact' => [['Telephone' => $text('+60123456789')]],
            ]]]],
            'PaymentTerms' => [['Note' => $text('30 days')]],
            // 59.70 - 1.75 = 57.95, and 10% of it is 5.795.
            'TaxTotal' => [[
                'TaxAmount' => $money(5.8),
                'TaxSubtotal' => [['TaxableAmount' => $money(57.95), 'TaxAmount' => $money(5.8), 'TaxCategory' => $category]],
            ]],
            'LegalMonetaryTotal' => [[
                'LineExtensionAmount' => $money(57.95),
                'TaxExclusiveAmount' => $money(57.95),
                'TaxInclusiveAmount' => $money(63.75),
                'PayableRoundingAmount' => $money(0),
                'PayableAmount' => $money(63.75),
            ]],
            'InvoiceLine' => [[
                'ID' => $text('1'),
                'InvoicedQuantity' => [['_' => 3, 'unitCode' => 'MTR']],
                'LineExtensionAmount' => $money(57.95),
                'AllowanceCharge' => [['ChargeIndicator' => [['_' => false]], 'AllowanceChargeReason' => $text('Discount'), 'Amount' => $money(1.75)]],
                'TaxTotal' => [[
                    'TaxAmount' => $money(5.8),
                    'TaxSubtotal' => [['TaxableAmount' => $money(57.95), 'TaxAmount' => $money(5.8), 'Percent' => [['_' => 10]], 'TaxCategory' => $category]],
                ]],
                'Item' => [['CommodityClassification' => [['ItemClassificationCode' => [['_' => '022', 'listID' => 'CLASS']]]], 'Description' => $text('Cable')]],
                'Price' => [['PriceAmount' => $money(19.9)]],
                'ItemPriceExtension' => [['Amount' => $money(59.7)]],
            ]],
        ]],
    ]);
});

test('writes the five-sen rounding, also when it is negative', function (string $price, float $rounding, float $payable) {
    $invoice = issuedIn($this->company, $price, ['round_to_five_sen' => true]);
    $document = ($this->document)($invoice);

    expect(valueAt($document, 'LegalMonetaryTotal.PayableRoundingAmount'))->toBe($rounding)
        ->and(valueAt($document, 'LegalMonetaryTotal.PayableAmount'))->toBe($payable);
})->with(['up' => ['10.03', 0.02, 10.05], 'down' => ['10.12', -0.02, 10.1]]);

test('gives the reason of an exemption, on the line and for the invoice', function () {
    $lines = [
        ($this->line)(),
        ($this->line)(['tax_rate_id' => ($this->exempt)('Certificate A')->id]),
        ($this->line)(['tax_rate_id' => ($this->exempt)('Certificate B')->id]),
        ($this->line)(['tax_rate_id' => ($this->exempt)('Certificate A')->id]),
    ];
    $document = ($this->document)(issuedIn($this->company, changes: ['lines' => $lines]));

    $exemptLine = $document['InvoiceLine'][1]['TaxTotal'][0]['TaxSubtotal'][0];
    expect($exemptLine['TaxableAmount'][0]['_'])->toBe(10)
        ->and($exemptLine['TaxAmount'][0]['_'])->toBe(0)
        ->and($exemptLine)->not->toHaveKey('Percent')
        ->and($exemptLine['TaxCategory'][0]['TaxExemptionReason'][0]['_'])->toBe('Certificate A');

    [$taxed, $exempt] = $document['TaxTotal'][0]['TaxSubtotal'];
    expect($taxed['TaxCategory'][0]['ID'][0]['_'])->toBe('01')
        ->and($taxed['TaxCategory'][0])->not->toHaveKey('TaxExemptionReason')
        ->and($exempt['TaxCategory'][0]['ID'][0]['_'])->toBe('E')
        ->and($exempt['TaxableAmount'][0]['_'])->toBe(30)
        ->and($exempt['TaxCategory'][0]['TaxExemptionReason'][0]['_'])->toBe('Certificate A, Certificate B');
});

test('keeps the reasons together within the 300 characters that LHDN allows', function () {
    $lines = array_map(
        fn (string $letter): array => ($this->line)(['tax_rate_id' => ($this->exempt)(str_repeat($letter, 290))->id]),
        ['a', 'b'],
    );
    $document = ($this->document)(issuedIn($this->company, changes: ['lines' => $lines]));

    $reason = $document['TaxTotal'][0]['TaxSubtotal'][0]['TaxCategory'][0]['TaxExemptionReason'][0]['_'];
    expect(mb_strlen($reason))->toBe(300);
});

test('leaves out what is empty', function () {
    $lines = [($this->line)(['unit_code' => null])];
    $document = ($this->document)(issuedIn($this->company, changes: ['lines' => $lines]));

    expect($document)->not->toHaveKey('PaymentTerms')
        ->and($document['InvoiceLine'][0])->not->toHaveKey('AllowanceCharge')
        ->and($document['InvoiceLine'][0]['InvoicedQuantity'][0])->toBe(['_' => 1]);
});

test('sends the ID of a seller who has no business registration with its own type', function () {
    $this->company->update(['tin' => 'IG12345678901', 'registration_type' => 'NRIC', 'registration_number' => '900101015555']);

    expect(identifiers(($this->document)(issuedIn($this->company)), 'AccountingSupplierParty'))
        ->toBe([['TIN', 'IG12345678901'], ['NRIC', '900101015555'], ['SST', 'NA'], ['TTX', 'NA']]);
});

test('an invoice from before the registration type was known has a business registration number', function () {
    $invoice = issuedIn($this->company);
    DB::table('sales_documents')->where('id', $invoice->id)
        ->update(['company_snapshot' => Crypt::encryptString((string) json_encode(Arr::except($invoice->company_snapshot, 'registration_type')))]);

    expect(identifiers(($this->document)($invoice), 'AccountingSupplierParty')[1])->toBe(['BRN', '202001234567']);
});

test('uses the fixed values of LHDN for the general public', function () {
    $customer = customerIn($this->company, ['name' => 'Walk-in Ali', 'is_general_public' => true]);
    $document = ($this->document)(issuedIn($this->company, changes: [
        'customer_id' => $customer->id, 'lines' => [($this->line)(['classification_code' => '004'])],
    ]));

    expect(identifiers($document, 'AccountingCustomerParty'))
        ->toBe([['TIN', 'EI00000000010'], ['BRN', 'NA'], ['SST', 'NA'], ['TTX', 'NA']])
        ->and(valueAt($document, 'AccountingCustomerParty.Party.PartyLegalEntity.RegistrationName'))->toBe('General Public')
        ->and(valueAt($document, 'AccountingCustomerParty.Party.Contact.Telephone'))->toBe('NA')
        ->and(valueAt($document, 'AccountingCustomerParty.Party.PostalAddress.AddressLine.Line'))->toBe('NA')
        ->and(valueAt($document, 'AccountingCustomerParty.Party.PostalAddress.CityName'))->toBe('NA')
        ->and(valueAt($document, 'AccountingCustomerParty.Party.PostalAddress.CountrySubentityCode'))->toBe('17');
});

test('keeps the state of a foreign customer as it is written', function () {
    $customer = customerIn($this->company, [
        ...CUSTOMER_DETAILS, 'id_type' => 'PASSPORT', 'id_value' => 'A12345678', 'sst_number' => 'A01-2345-67891012',
        'state' => 'Texas', 'country_code' => 'USA', 'phone' => '+1 512 555 0100', 'email' => 'buyer@example.test',
    ]);
    $document = ($this->document)(issuedIn($this->company, changes: ['customer_id' => $customer->id]));

    expect(identifiers($document, 'AccountingCustomerParty'))
        ->toBe([['TIN', 'C2584563200'], ['PASSPORT', 'A12345678'], ['SST', 'A01-2345-67891012'], ['TTX', 'NA']])
        ->and(valueAt($document, 'AccountingCustomerParty.Party.PostalAddress.CountrySubentityCode'))->toBe('Texas')
        ->and(valueAt($document, 'AccountingCustomerParty.Party.Contact.ElectronicMail'))->toBe('buyer@example.test');
});

test('uses the details from when it was issued', function () {
    $invoice = issuedIn($this->company);
    $this->company->update(['name' => 'New name']);
    currentCompany()->runFor($this->company, fn () => $invoice->customer->update(['name' => 'New customer']));

    expect(($this->json)($invoice))->toContain('Syarikat Contoh', 'Kedai Maju')->not->toContain('New name', 'New customer');
});

test('writes amounts exactly, also the largest and smallest', function () {
    $lines = [
        ($this->line)(['unit_price' => '99999999999.9999', 'tax_rate_id' => $this->salesTax->id]),
        ($this->line)(['quantity' => '0.0001', 'unit_price' => '0.0001']),
    ];
    $json = ($this->json)(issuedIn($this->company, changes: ['lines' => $lines]));

    expect($json)->toContain('"PriceAmount":[{"_":99999999999.9999,', '"InvoicedQuantity":[{"_":0.0001,', '"PriceAmount":[{"_":0.0001,')
        ->toContain('"TaxInclusiveAmount":[{"_":110000000000,')
        ->not->toMatch('/"_":-?[\d.]+E/i');
});

test('an invoice with the longest text stays within the 300 KB that LHDN allows', function () {
    $lines = array_fill(0, 100, ($this->line)(['description' => str_repeat('电', 300)]));

    expect(strlen(($this->json)(issuedIn($this->company, changes: ['lines' => $lines]))))->toBeLessThan(300_000);
});

test('refuses a draft', function () {
    ($this->json)(draftIn($this->company));
})->throws(LogicException::class);
