<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\TaxRate;
use App\Models\User;
use App\Tenancy\WrongCompanyException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function taxRate(array $changes = []): array
{
    return [
        'name' => 'Consulting service tax',
        'tax_type_code' => '02',
        'percentage' => '8.00',
        'is_exempt' => false,
        'exemption_reason' => null,
        ...$changes,
    ];
}

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create();
    $this->otherCompany = Company::factory()->create();
    // The defaults have their own test, so these start without any.
    DB::table('tax_rates')->delete();
    User::factory()->create(['email' => DevelopmentActor::EMAIL])
        ->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->url = "/api/companies/{$this->company->id}/tax-rates";
});

test('creates a tax rate in the current company', function () {
    $response = $this->postJson($this->url, taxRate())->assertCreated();

    $id = $response->json('data.id');
    $response->assertExactJson(['data' => ['id' => $id, ...taxRate()]]);
    $this->assertDatabaseHas('tax_rates', ['id' => $id, 'company_id' => $this->company->id, ...taxRate()]);
});

test('shows, replaces and deletes a tax rate', function () {
    $id = taxRateIn($this->company)->id;
    $changed = taxRate(['name' => 'Exempt buyer', 'tax_type_code' => 'E', 'percentage' => '0.00',
        'is_exempt' => true, 'exemption_reason' => 'Certificate ABC-123']);

    $this->putJson("{$this->url}/{$id}", $changed)
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $id, ...$changed]]);
    $this->getJson("{$this->url}/{$id}")
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $id, ...$changed]]);
    $this->deleteJson("{$this->url}/{$id}")->assertNoContent();

    $this->assertDatabaseMissing('tax_rates', ['id' => $id]);
});

test('a tax rate that a product uses cannot be deleted', function () {
    $rate = taxRateIn($this->company);
    $product = productIn($this->company, ['default_tax_rate_id' => $rate->id]);

    $this->deleteJson("{$this->url}/{$rate->id}")
        ->assertConflict()
        ->assertExactJson(['message' => 'Products or invoices still use this tax rate, so it cannot be deleted.']);
    $this->assertDatabaseHas('tax_rates', ['id' => $rate->id]);

    currentCompany()->runFor($this->company, fn () => $product->delete());
    $this->deleteJson("{$this->url}/{$rate->id}")->assertNoContent();
});

test('lists the tax rates of the current company by name, in pages', function () {
    foreach (range(1, 21) as $number) {
        taxRateIn($this->company, ['name' => sprintf('Rate %02d', $number)]);
    }
    taxRateIn($this->otherCompany, ['name' => 'Rate 00']);

    $this->getJson($this->url)
        ->assertOk()
        ->assertJsonCount(20, 'data')
        ->assertJsonPath('data.0.name', 'Rate 01')
        ->assertJsonPath('meta.total', 21)
        ->assertJsonPath('meta.last_page', 2);
    $this->getJson("{$this->url}?page=2")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Rate 21');
});

test('rejects an invalid field and saves nothing', function (string $field, mixed $value) {
    $this->postJson($this->url, taxRate([$field => $value]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    $this->assertDatabaseEmpty('tax_rates');
})->with([
    'missing name' => ['name', ''],
    'long name' => ['name', str_repeat('a', 101)],
    'missing tax type' => ['tax_type_code', ''],
    'tax type LHDN does not have' => ['tax_type_code', '07'],
    'missing percentage' => ['percentage', null],
    'negative percentage' => ['percentage', '-1'],
    'percentage above 100' => ['percentage', '100.01'],
    'three decimals' => ['percentage', '6.125'],
    'percentage in words' => ['percentage', 'eight'],
    'missing exempt flag' => ['is_exempt', null],
    'long reason' => ['exemption_reason', str_repeat('a', 301)],
    'unknown field' => ['company_id', 'another-company'],
]);

test('an exempt rate without a reason cannot be saved', function (?string $reason) {
    $rate = taxRateIn($this->company);
    $body = taxRate(['tax_type_code' => 'E', 'is_exempt' => true, 'exemption_reason' => $reason]);

    $this->postJson($this->url, $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['exemption_reason' => 'An exempt tax rate needs a reason.']);
    $this->putJson("{$this->url}/{$rate->id}", $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('exemption_reason');

    expect(DB::table('tax_rates')->where('is_exempt', true)->exists())->toBeFalse();
})->with(['no reason' => [null], 'empty' => [''], 'only spaces' => ['   ']]);

test('tax type E cannot be saved without the exempt flag', function (?string $reason) {
    $rate = taxRateIn($this->company);
    $body = taxRate(['tax_type_code' => 'E', 'is_exempt' => false, 'exemption_reason' => $reason]);

    foreach ([$this->postJson($this->url, $body), $this->putJson("{$this->url}/{$rate->id}", $body)] as $response) {
        $response->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['is_exempt' => 'Tax type E (Tax exemption) must be marked as exempt.']);
    }

    expect(DB::table('tax_rates')->pluck('tax_type_code')->all())->toBe(['02']);
})->with(['no reason' => [null], 'with a reason' => ['Certificate ABC-123']]);

test('the exempt flag cannot be saved with another tax type than E', function (string $type) {
    $rate = taxRateIn($this->company);
    $body = taxRate(['tax_type_code' => $type, 'percentage' => '0.00', 'is_exempt' => true,
        'exemption_reason' => 'Certificate ABC-123']);

    foreach ([$this->postJson($this->url, $body), $this->putJson("{$this->url}/{$rate->id}", $body)] as $response) {
        $response->assertUnprocessable()->assertOnlyJsonValidationErrors([
            'tax_type_code' => 'An exempt tax rate must use tax type E (Tax exemption).',
        ]);
    }

    expect(DB::table('tax_rates')->where('is_exempt', true)->exists())->toBeFalse();
})->with(['01', '02', '03', '04', '05', '06']);

test('an exempt rate cannot have another percentage than 0', function (string $percentage) {
    $rate = taxRateIn($this->company);
    $body = taxRate(['tax_type_code' => 'E', 'percentage' => $percentage, 'is_exempt' => true,
        'exemption_reason' => 'Certificate ABC-123']);

    foreach ([$this->postJson($this->url, $body), $this->putJson("{$this->url}/{$rate->id}", $body)] as $response) {
        $response->assertUnprocessable()
            ->assertOnlyJsonValidationErrors(['percentage' => 'An exempt tax rate must be 0%.']);
    }

    expect(DB::table('tax_rates')->where('is_exempt', true)->exists())->toBeFalse();
})->with(['0.01', '8.00', '101', '-1']);

test('an exempt rate of 0 can be written in different ways', function (string|int $percentage) {
    $this->postJson($this->url, taxRate(['tax_type_code' => 'E', 'percentage' => $percentage,
        'is_exempt' => true, 'exemption_reason' => 'Certificate ABC-123']))
        ->assertCreated()
        ->assertJsonPath('data.percentage', '0.00');
})->with([0, '0', '0.00']);

test('the database also refuses an exempt rate without a reason', function (?string $reason) {
    expect(fn () => taxRateIn($this->company, ['tax_type_code' => 'E', 'percentage' => '0.00', 'is_exempt' => true,
        'exemption_reason' => $reason]))
        ->toThrow(QueryException::class, 'tax_rates_exemption_reason_check');
})->with(['no reason' => [null], 'only spaces' => ['   ']]);

test('the database also refuses tax type E without the exempt flag, and the flag without type E', function (string $type, bool $isExempt) {
    $rate = taxRateIn($this->company);
    $changes = ['tax_type_code' => $type, 'percentage' => '0.00', 'is_exempt' => $isExempt,
        'exemption_reason' => 'Certificate ABC-123'];

    expect(fn () => taxRateIn($this->company, $changes))
        ->toThrow(QueryException::class, 'tax_rates_exempt_type_check')
        ->and(fn () => DB::table('tax_rates')->where('id', $rate->id)->update($changes))
        ->toThrow(QueryException::class, 'tax_rates_exempt_type_check');
})->with(['type E, not exempt' => ['E', false], 'type 02, exempt' => ['02', true]]);

test('the database also refuses an exempt rate with another percentage than 0', function () {
    $rate = taxRateIn($this->company);
    $changes = ['tax_type_code' => 'E', 'percentage' => '0.01', 'is_exempt' => true,
        'exemption_reason' => 'Certificate ABC-123'];

    expect(fn () => taxRateIn($this->company, $changes))
        ->toThrow(QueryException::class, 'tax_rates_exempt_percentage_check')
        ->and(fn () => DB::table('tax_rates')->where('id', $rate->id)->update($changes))
        ->toThrow(QueryException::class, 'tax_rates_exempt_percentage_check');
});

test('T-24: a tax rate of another company looks like one that does not exist', function (string $method) {
    config(['app.debug' => false]);
    $foreign = taxRateIn($this->otherCompany, ['name' => 'Secret rate']);
    $missingId = strtolower((string) Str::ulid());

    $forbidden = $this->json($method, "{$this->url}/{$foreign->id}", taxRate())->assertNotFound();
    $missing = $this->json($method, "{$this->url}/{$missingId}", taxRate())->assertNotFound();

    expect(str_replace($foreign->id, 'ID', (string) $forbidden->getContent()))
        ->toBe(str_replace($missingId, 'ID', (string) $missing->getContent()));
    $this->assertDatabaseHas('tax_rates', ['id' => $foreign->id, 'name' => 'Secret rate']);
})->with(['GET', 'PUT', 'DELETE']);

test('T-25: a tax rate cannot be assigned to another company', function () {
    $rate = taxRateIn($this->company);

    expect(fn () => currentCompany()->runFor(
        $this->company,
        fn () => $rate->company()->associate($this->otherCompany)->save(),
    ))->toThrow(WrongCompanyException::class)
        ->and(DB::table('tax_rates')->value('company_id'))->toBe($this->company->id);
});

test('T-25: tax rate queries only reach the current company', function () {
    $own = taxRateIn($this->company);
    taxRateIn($this->otherCompany);

    expect(currentCompany()->runFor($this->company, fn () => TaxRate::pluck('id')->all()))->toBe([$own->id]);
});
