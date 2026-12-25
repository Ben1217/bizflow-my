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

test('there are enough shared cases', function () {
    expect(count(moneyVectors()))->toBeGreaterThanOrEqual(FEWEST_MONEY_VECTORS);
});
