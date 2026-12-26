<?php

use App\MyInvois\MalaysianState;

test('finds the code of LHDN for a state', function (string $state, ?string $code) {
    expect(MalaysianState::codeOf($state))->toBe($code);
})->with([
    'the code itself' => ['14', '14'],
    'a name' => ['Selangor', '10'],
    'small letters and spaces' => ['  negeri   sembilan ', '05'],
    'a short name of a federal territory' => ['Kuala Lumpur', '14'],
    'the full name of a federal territory' => ['Wilayah Persekutuan Kuala Lumpur', '14'],
    'an abbreviation' => ['W.P. Labuan', '15'],
    'an English name' => ['Penang', '07'],
    'not applicable, which is not for Malaysia' => ['17', null],
    'a code without its zero' => ['1', null],
    'another place' => ['Texas', null],
    'nothing' => ['', null],
]);
