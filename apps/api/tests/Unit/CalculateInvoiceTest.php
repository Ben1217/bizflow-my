<?php

use App\Actions\CalculateInvoice;
use App\Enums\TaxType;
use App\Invoicing\InvoiceLine;

const FEWEST_MONEY_VECTORS = 30;

test('calculates the shared case', function (array $vector) {
    $lines = array_map(fn (array $line): InvoiceLine => new InvoiceLine(
        quantity: $line['quantity'],
        unitPrice: $line['unit_price'],
        discount: $line['discount'],
        taxType: $line['tax_type_code'] === null ? null : TaxType::from($line['tax_type_code']),
        percentage: $line['percentage'],
    ), $vector['lines']);

    $amounts = (new CalculateInvoice)->handle($lines, roundToFiveSen: $vector['round_to_five_sen']);

    expect($amounts->toArray())->toBe($vector['expected']);
})->with(moneyVectors());

// Only the calculation: an invoice takes at most 100 lines, see SaveInvoiceRequest.
test('M-9: 200 lines of 0.01 are exactly 2.00', function () {
    $line = new InvoiceLine(quantity: '1', unitPrice: '0.01', discount: '0', taxType: TaxType::NotApplicable, percentage: '0.00');

    $amounts = (new CalculateInvoice)->handle(array_fill(0, 200, $line), roundToFiveSen: false)->toArray();

    expect($amounts['lines'])->toHaveCount(200)
        ->and($amounts['tax_subtotals'])->toBe([['tax_type_code' => '06', 'taxable' => '2.00', 'tax' => '0.00']])
        ->and($amounts['total_excluding_tax'])->toBe('2.00')
        ->and($amounts['total_payable'])->toBe('2.00');
});

test('there are enough shared cases', function () {
    expect(count(moneyVectors()))->toBeGreaterThanOrEqual(FEWEST_MONEY_VECTORS);
});
