<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create();
    $this->otherCompany = Company::factory()->create();
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->url = "/api/companies/{$this->company->id}/invoices";
    $this->idsFor = fn (array $query): array => $this->getJson("{$this->url}?".http_build_query($query))
        ->assertOk()
        ->json('data.*.id');
});

test('lists invoices with only what the list shows', function () {
    $customer = customerIn($this->company);
    $invoice = draftIn($this->company, [
        'customer_id' => $customer->id, 'due_date' => '2027-01-31', 'total_payable' => '1234.5', 'notes' => 'Private',
    ]);

    $this->getJson($this->url)->assertOk()->assertJsonPath('data', [[
        'id' => $invoice->id,
        'number' => null,
        'status' => 'draft',
        'needs_attention' => false,
        'customer_name' => $customer->name,
        'issue_date' => null,
        'due_date' => '2027-01-31',
        'total_payable' => '1234.50',
        'updated_at' => $invoice->updated_at->toJSON(),
    ]]);
});

test('shows the newest invoices first, in pages', function () {
    $ids = array_map(fn (): string => draftIn($this->company)->id, range(1, 21));

    $this->getJson($this->url)->assertJsonPath('meta.total', 21)->assertJsonPath('meta.last_page', 2);
    expect([...($this->idsFor)([]), ...($this->idsFor)(['page' => 2])])->toBe(array_reverse($ids));
});

test('takes as many queries for many invoices as for one', function () {
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->idsFor)([]);

        return count(DB::getQueryLog());
    };
    draftIn($this->company, ['customer_id' => customerIn($this->company)->id]);
    // The first request of a test also looks up the user.
    $queries();
    $forOne = $queries();
    draftIn($this->company, ['customer_id' => customerIn($this->company)->id]);
    draftIn($this->company, ['customer_id' => customerIn($this->company)->id]);

    expect($queries())->toBe($forOne);
});

test('filters by status', function () {
    $draft = draftIn($this->company)->id;
    $queued = draftIn($this->company, ['status' => 'queued', 'number' => 'INV-000001'])->id;

    expect(($this->idsFor)(['status' => 'draft']))->toBe([$draft])
        ->and(($this->idsFor)(['status' => 'queued']))->toBe([$queued])
        ->and(($this->idsFor)(['status' => '']))->toBe([$queued, $draft]);
});

test('searches in the number and the customer name', function () {
    $maju = draftIn($this->company, ['customer_id' => customerIn($this->company, ['name' => 'Kedai Maju'])->id])->id;
    $issued = draftIn($this->company, ['status' => 'queued', 'number' => 'INV-000017'])->id;
    draftIn($this->company, ['customer_id' => customerIn($this->company, ['name' => '100% Cotton'])->id]);

    expect(($this->idsFor)(['search' => 'maju']))->toBe([$maju])
        ->and(($this->idsFor)(['search' => '0017']))->toBe([$issued])
        ->and(($this->idsFor)(['search' => 'maju', 'status' => 'queued']))->toBe([])
        ->and(($this->idsFor)(['search' => 'nobody']))->toBe([])
        // These stand for any text in LIKE, so they must only find themselves.
        ->and(($this->idsFor)(['search' => '%']))->toHaveCount(1)
        ->and(($this->idsFor)(['search' => '_']))->toBe([]);
});

test('refuses invalid filters', function (array $query, string $field) {
    $this->getJson("{$this->url}?".http_build_query($query))
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors($field);
})->with([
    'unknown status' => [['status' => 'paid'], 'status'],
    'status as a list' => [['status' => ['draft']], 'status'],
    'long search' => [['search' => str_repeat('a', 301)], 'search'],
]);

test('T-24: invoices of another company are never listed or found', function () {
    $foreign = customerIn($this->otherCompany, ['name' => 'Kedai Maju']);
    draftIn($this->otherCompany, ['customer_id' => $foreign->id]);
    draftIn($this->otherCompany, ['status' => 'queued', 'number' => 'INV-000001']);

    expect(($this->idsFor)([]))->toBe([])
        ->and(($this->idsFor)(['search' => 'maju']))->toBe([])
        ->and(($this->idsFor)(['search' => 'INV']))->toBe([])
        ->and(($this->idsFor)(['status' => 'queued']))->toBe([]);
});
