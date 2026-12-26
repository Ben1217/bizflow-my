<?php

use App\MyInvois\PhoneNumber;

test('writes a phone number the way LHDN wants it', function (string $phone, ?string $country, string $expected) {
    expect(PhoneNumber::format($phone, $country))->toBe($expected);
})->with([
    'already right' => ['+60123456789', 'MYS', '+60123456789'],
    'with spaces, brackets and dashes' => ['+60 (3) 1234-5678', 'MYS', '+60312345678'],
    'a number inside Malaysia' => ['012-345 6789', 'MYS', '+60123456789'],
    'a number inside another country, whose code is not known' => ['020 7946 0000', 'GBR', '02079460000'],
]);

test('knows which numbers LHDN accepts', function (string $phone, bool $isValid) {
    expect(PhoneNumber::isValid($phone, 'MYS'))->toBe($isValid);
})->with([
    'normal' => ['03-1234 5678', true],
    'the shortest' => ['12345678', true],
    'too short' => ['1234567', false],
    'only signs' => ['(---) (---)', false],
    'too long once it is complete' => ['01234567890123456789', false],
]);
