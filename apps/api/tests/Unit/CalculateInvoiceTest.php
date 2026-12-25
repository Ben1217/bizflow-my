<?php

use App\Actions\CalculateInvoice;
use App\Enums\TaxType;
use App\Invoicing\InvoiceLine;

const MONEY_VECTORS = __DIR__.'/../../../../fixtures/money-vectors.json';

const FEWEST_MONEY_VECTORS = 30;

/**
 * The frontend reads the same file, see apps/web/tests/invoice-amounts.test.ts.
 *
 * @return array<string, array{array<string, mixed>}>
 */
function moneyVectors(): array
{
    $vectors = json_decode((string) file_get_contents(MONEY_VECTORS), true, flags: JSON_THROW_ON_ERROR);

    return array_combine(array_column($vectors, 'name'), array_map(fn (array $vector): array => [$vector], $vectors));
}

test('calculates the shared case', function (array $vector) {
    $lines = array_map(fn (array $line): InvoiceLine => new InvoiceLine(
        quantity: $line['quantity'],
        unitPrice: $line['unit_price'],
        discount: $line['discount'],
        taxType: TaxType::from($line['tax_type_code']),
        percentage: $line['percentage'],
    ), $vector['lines']);

    $amounts = (new CalculateInvoice)->handle($lines, roundToFiveSen: $vector['round_to_five_sen']);

    expect($amounts->toArray())->toBe($vector['expected']);
})->with(moneyVectors());

test('there are enough shared cases', function () {
    expect(count(moneyVectors()))->toBeGreaterThanOrEqual(FEWEST_MONEY_VECTORS);
});
