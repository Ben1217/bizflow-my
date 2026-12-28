<?php

use App\MyInvois\DocumentService;
use App\MyInvois\IdentityService;
use App\MyInvois\ServerAddress;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Support\Facades\Http;

const PRODUCTION_ADDRESSES = [
    'the API' => 'https://api.myinvois.hasil.gov.my',
    'the website' => 'https://myinvois.hasil.gov.my',
    'with a slash and capitals' => 'https://API.MyInvois.Hasil.gov.my/',
    'with a dot at the end' => 'https://api.myinvois.hasil.gov.my.',
    'with a port and a user' => 'https://preprod@api.myinvois.hasil.gov.my:443',
    'an address of LHDN that nobody knows yet' => 'https://new.hasil.gov.my',
];

test('the production addresses of LHDN are refused unless a setting allows them', function (string $address) {
    config(['myinvois.api_url' => $address]);

    expect(fn () => ServerAddress::of('api_url'))
        ->toThrow(LogicException::class, 'MYINVOIS_API_URL is a production address of LHDN, and MYINVOIS_ALLOW_PRODUCTION is not true.');

    config(['myinvois.allow_production' => true]);
    expect(ServerAddress::of('api_url'))->toBe(rtrim($address, '/'));
})->with(PRODUCTION_ADDRESSES);

test('the switch is off by default, and only true turns it on', function (mixed $value) {
    config(['myinvois.api_url' => 'https://api.myinvois.hasil.gov.my', 'myinvois.allow_production' => $value]);

    expect(fn () => ServerAddress::of('api_url'))->toThrow(LogicException::class);
})->with(['the default' => fn () => (require config_path('myinvois.php'))['allow_production'], 'no' => 'no', 'text' => 'false', 'one' => '1', 'missing' => null]);

test('the sandbox, the fake server and other addresses need no switch', function (string $address) {
    config(['myinvois.api_url' => $address]);

    expect(ServerAddress::of('api_url'))->toBe($address);
})->with(['https://preprod-api.myinvois.hasil.gov.my', 'https://preprod.myinvois.hasil.gov.my', 'http://fake-myinvois:8000', 'https://hasil.gov.my.example.test']);

test('something that is not an address is refused', function () {
    config(['myinvois.api_url' => 'https:///api.myinvois.hasil.gov.my']);

    expect(fn () => ServerAddress::of('api_url'))->toThrow(LogicException::class, 'MYINVOIS_API_URL is not a web address.');
});

test('neither a login nor an invoice leaves for production without the switch', function () {
    Http::fake();
    config(['myinvois.identity_url' => 'https://api.myinvois.hasil.gov.my', 'myinvois.api_url' => 'https://api.myinvois.hasil.gov.my']);

    expect(fn () => app(IdentityService::class)->logIn('client', 'secret'))->toThrow(LogicException::class)
        ->and(fn () => app(DocumentService::class)->submit('token', '{}', 'INV-000001'))->toThrow(LogicException::class);

    Http::assertNothingSent();
});

test('the development server passes the switch on to the app', function () {
    expect(ServeCommand::$passthroughVariables)->toContain('MYINVOIS_ALLOW_PRODUCTION');
});
