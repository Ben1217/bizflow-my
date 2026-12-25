<?php

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

// A separate process proves that the application really refuses to boot.
function bootApplication(string $environment, string $authDriver): ProcessResult
{
    return Process::path(base_path())
        ->env(['APP_ENV' => $environment, 'AUTH_DRIVER' => $authDriver])
        ->run([PHP_BINARY, 'artisan', 'env']);
}

test('T-33: refuses to start in production with the dev driver', function () {
    $result = bootApplication('production', 'dev');

    expect($result->successful())->toBeFalse()
        ->and($result->output().$result->errorOutput())
        ->toContain('AUTH_DRIVER=dev is not allowed in production');
});

test('T-33: refuses to start with the dev driver outside local and testing', function (string $environment) {
    $result = bootApplication($environment, 'dev');

    expect($result->successful())->toBeFalse()
        ->and($result->output().$result->errorOutput())->toContain('AUTH_DRIVER=dev is not allowed in');
})->with(['staging', 'prod', 'Production', 'development']);

test('T-33: starts with any other combination', function (string $environment, string $authDriver) {
    expect(bootApplication($environment, $authDriver)->successful())->toBeTrue();
})->with([
    'production with the session driver' => ['production', 'session'],
    'staging with the session driver' => ['staging', 'session'],
    'local with the dev driver' => ['local', 'dev'],
    'testing with the dev driver' => ['testing', 'dev'],
]);
