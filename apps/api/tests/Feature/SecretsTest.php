<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\User;
use App\MyInvois\AccessTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

// Every secret here starts with this. A stack trace shows only the first 15 characters of a text.
const SECRET_MARK = 'hush-';

const SECRET_DETAILS = ['client_id' => 'client-id-abcd', 'client_secret_1' => 'hush-first-client-secret', 'client_secret_2' => 'hush-second-client-secret'];

const UNEXPECTED = 'Broken on purpose';

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    // With debug on, an error also answers with its details, so this is the strictest setting.
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER, 'app.debug' => true]);
    $this->logFile = (string) tempnam(sys_get_temp_dir(), 'secrets');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $this->logFile, 'logging.channels.single.level' => 'debug']);
    Log::forgetChannel('single');

    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->url = "/api/companies/{$this->company->id}";

    $this->login = fn () => Http::response(['access_token' => 'hush-access-token', 'token_type' => 'Bearer', 'expires_in' => 3600]);
    $this->api = fn () => Http::response('', 503);
    Http::fake([
        '*/connect/token' => fn (Request $request) => ($this->login)($request),
        'https://api.myinvois.test/*' => fn (Request $request) => ($this->api)($request),
    ]);

    $this->answers = [];
    $this->call = function (string $method, string $path, array $body = []): TestResponse {
        $answer = $this->json($method, $path, $body);
        // A PDF is a file, and the others are text.
        $this->answers["{$method} {$path}"] = $answer->headers.$answer->getContent();

        return $answer;
    };
    $this->connect = fn (): TestResponse => ($this->call)('PUT', "{$this->url}/myinvois-connection", SECRET_DETAILS);
    $this->forgetToken = fn () => currentCompany()->runFor(
        $this->company, fn () => app(AccessTokens::class)->forget(MyInvoisConnection::query()->sole()),
    );
    $this->assertNothingLeaked = function (): void {
        // Only names the place, so that a failure does not print a secret either.
        $leaks = array_keys(array_filter(
            [...$this->answers, 'the log' => (string) file_get_contents($this->logFile)],
            fn (string $text): bool => str_contains($text, SECRET_MARK),
        ));
        expect($leaks)->toBe([]);
    };
});

afterEach(fn () => unlink($this->logFile));

test('T-27: no page of the app gives back a secret or the token', function () {
    ($this->connect)()->assertCreated();
    $customer = customerIn($this->company);
    $product = productIn($this->company, ['track_stock' => true]);
    $rate = taxRateIn($this->company);
    $invoice = validIn($this->company);
    paymentOf($invoice);
    $draft = draftIn($this->company);
    $ids = [
        '{company}' => $this->company->id, '{customer}' => $customer->id, '{product}' => $product->id,
        '{taxRate}' => $rate->id, '{invoice}' => $invoice->id,
        '{creditNote}' => creditNoteOf($invoice)->id, '{debitNote}' => debitNoteOf($invoice)->id,
    ];

    $pages = array_filter(apiRoutes(), fn (array $route): bool => $route['method'] === 'GET');
    foreach ($pages as ['uri' => $uri]) {
        // This page is only for drafts.
        $pageIds = str_ends_with($uri, 'unprintable-text') ? [...$ids, '{invoice}' => $draft->id] : $ids;
        $answer = ($this->call)('GET', '/'.strtr($uri, $pageIds));
        // Another status would mean that the page was never really shown.
        expect($answer->status())->toBe(200, "GET {$uri}");
    }

    expect($this->answers)->toHaveCount(count($pages) + 1);
    ($this->assertNothingLeaked)();
});

test('T-27: no error answer and no log line has a secret or the token', function (Closure $login, Closure $api, int $status, ?string $logged) {
    ($this->connect)()->assertCreated();
    $invoice = issuedIn($this->company);
    $customer = customerIn($this->company, CUSTOMER_DETAILS);
    $submitted = validIn($this->company);
    [$this->login, $this->api] = [$login, $api];
    $sendAndCheck = function () use ($invoice, $customer, $submitted): void {
        ($this->call)('POST', "{$this->url}/invoices/{$invoice->id}/send");
        ($this->call)('POST', "{$this->url}/customers/{$customer->id}/check-tin");
        ($this->call)('POST', "{$this->url}/invoices/{$submitted->id}/cancel", ['reason' => 'Wrong goods']);
    };

    // First with the token that is still kept, and then with a new login.
    $sendAndCheck();
    ($this->assertNothingLeaked)();
    ($this->forgetToken)();
    $sendAndCheck();
    ($this->connect)()->assertStatus($status);

    if ($logged !== null) {
        // Proves that this is the log of the app, and that it has stack traces.
        expect((string) file_get_contents($this->logFile))->toContain($logged, '#0 ');
    }
    ($this->assertNothingLeaked)();
})->with([
    'the login is refused, and LHDN repeats the secret' => [
        fn (Request $request) => Http::response(['error' => 'invalid_client', 'error_description' => "Wrong: {$request['client_secret']}"], 400),
        fn () => Http::response('', 401), 422, null,
    ],
    'LHDN is down, and repeats the secret' => [
        fn (Request $request) => Http::response("Down: {$request['client_secret']}", 503),
        fn (Request $request) => Http::response("Down: {$request->header('Authorization')[0]}", 503), 502, null,
    ],
    'LHDN cannot be reached' => [fn () => Http::failedConnection(), fn () => Http::failedConnection(), 502, null],
    'an unexpected error' => [
        fn () => throw new Error(UNEXPECTED), fn () => throw new Error(UNEXPECTED), 500, UNEXPECTED,
    ],
]);

test('T-27: trouble while saving the secrets does not show them', function () {
    MyInvoisConnection::saving(fn () => throw new Error(UNEXPECTED));

    ($this->connect)()->assertInternalServerError();

    expect((string) file_get_contents($this->logFile))->toContain(UNEXPECTED, '#0 ');
    ($this->assertNothingLeaked)();
});
