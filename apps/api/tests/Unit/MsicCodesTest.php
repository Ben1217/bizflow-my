<?php

use App\MyInvois\MsicCodes;

test('has a clean description for every code', function () {
    expect(MsicCodes::DESCRIPTIONS)->toHaveCount(1174)
        ->and(MsicCodes::descriptionOf('46510'))->toBe('Wholesale of computer hardware, software and peripherals')
        ->and(MsicCodes::descriptionOf('01111'))->toBe('Growing of maize')
        ->and(MsicCodes::descriptionOf('99998'))->toBeNull();

    foreach (MsicCodes::DESCRIPTIONS as $code => $description) {
        // PHP turns keys such as "46510" into whole numbers, and leaves "01111" alone.
        expect((string) $code)->toMatch('/^\d{5}$/D')
            ->and($description)->toMatch('/^[!-~](?:[ -~é]*[!-~])?$/Du')->not->toContain('  ');
    }
});
