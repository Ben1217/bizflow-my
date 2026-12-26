<?php

use App\Invoicing\PrintedNumber;

test('money gets commas and keeps every digit', function (string $amount, string $printed) {
    expect(PrintedNumber::money($amount))->toBe($printed);
})->with([
    ['0.00', '0.00'], ['999.99', '999.99'], ['1000.00', '1,000.00'], ['-0.01', '-0.01'],
    ['9999999999999.99', '9,999,999,999,999.99'],
]);

test('a price keeps at least two decimals, and more only when it has them', function (string $price, string $printed) {
    expect(PrintedNumber::price($price))->toBe($printed);
})->with([['19.9000', '19.90'], ['0.0875', '0.0875'], ['1234.5670', '1,234.567'], ['100.0000', '100.00'], ['0.0000', '0.00']]);

test('a quantity loses needless zeros', function (string $quantity, string $printed) {
    expect(PrintedNumber::quantity($quantity))->toBe($printed);
})->with([['3.0000', '3'], ['2.5000', '2.5'], ['100.0000', '100'], ['1000.0001', '1,000.0001']]);
