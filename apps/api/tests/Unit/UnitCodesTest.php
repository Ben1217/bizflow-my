<?php

use App\Invoicing\UnitCodes;

test('has the same codes as the list that the browser suggests', function () {
    $codes = UnitCodes::ALL;
    sort($codes, SORT_STRING);

    // The same digest is in apps/web/tests/unit-codes.test.ts. Change both lists together, and then both digests.
    expect($codes)->toHaveCount(2163)
        ->and(array_unique($codes))->toHaveCount(2163)
        ->and(hash('sha256', implode(',', $codes)))->toBe('fdc0dba2587ee7590f565d075601b579352df112ac4b4c51381132447babb426');
});

test('knows the codes that LHDN lists, and no others', function (string $code, bool $isKnown) {
    expect(UnitCodes::has($code))->toBe($isKnown);
})->with([
    'letters' => ['KGM', true],
    'only digits' => ['10', true],
    'gross ton, which only the page of LHDN has' => ['GT', true],
    'not on the list' => ['PCE', false],
    'digits that only look equal' => ['010', false],
    'small letters' => ['kgm', false],
]);
