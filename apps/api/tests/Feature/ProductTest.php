<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Tenancy\WrongCompanyException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create();
    $this->otherCompany = Company::factory()->create();
    User::factory()->create(['email' => DevelopmentActor::EMAIL])
        ->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->url = "/api/companies/{$this->company->id}/products";

    $this->product = [
        'sku' => 'CBL-001',
        'name' => 'Network cable',
        'description' => 'Cat 6, sold per metre',
        'unit_code' => 'MTR',
        'unit_price' => '19.9000',
        'default_tax_rate_id' => taxRateIn($this->company)->id,
        'classification_code' => '022',
        'track_stock' => true,
        'reorder_level' => '10.5000',
    ];
});

test('creates a product in the current company', function () {
    $response = $this->postJson($this->url, $this->product)->assertCreated();

    $id = $response->json('data.id');
    $response->assertExactJson(['data' => ['id' => $id, ...$this->product]]);
    $this->assertDatabaseHas('products', ['id' => $id, 'company_id' => $this->company->id, ...$this->product]);
});

test('shows, replaces and deletes a product', function () {
    $id = productIn($this->company)->id;
    $saved = ['data' => ['id' => $id, ...$this->product]];

    $this->putJson("{$this->url}/{$id}", $this->product)->assertOk()->assertExactJson($saved);
    $this->getJson("{$this->url}/{$id}")->assertOk()->assertExactJson($saved);
    $this->deleteJson("{$this->url}/{$id}")->assertNoContent();

    $this->assertDatabaseMissing('products', ['id' => $id]);
});

test('only the description and the reorder level may be empty', function () {
    $this->postJson($this->url, [...$this->product, 'description' => '', 'track_stock' => false, 'reorder_level' => ''])
        ->assertCreated()
        ->assertJsonPath('data.description', null)
        ->assertJsonPath('data.reorder_level', null);
});

test('prices are text with four decimals and lose nothing', function (string $sent, string $returned) {
    $id = $this->postJson($this->url, [...$this->product, 'unit_price' => $sent])
        ->assertCreated()
        ->assertJsonPath('data.unit_price', $returned)
        ->json('data.id');

    $this->getJson("{$this->url}/{$id}")->assertJsonPath('data.unit_price', $returned);
    $this->getJson($this->url)->assertJsonPath('data.0.unit_price', $returned);
    expect(DB::table('products')->value('unit_price'))->toBe($returned);
})->with([
    'one decimal' => ['19.9', '19.9000'],
    'whole number' => ['20', '20.0000'],
    'smallest step' => ['0.0001', '0.0001'],
    'free' => ['0', '0.0000'],
    'highest price' => ['99999999999.9999', '99999999999.9999'],
]);

test('rejects an invalid field and saves nothing', function (string $field, mixed $value) {
    $this->postJson($this->url, [...$this->product, $field => $value])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    $this->assertDatabaseEmpty('products');
})->with([
    'missing SKU' => ['sku', ''],
    'long SKU' => ['sku', str_repeat('a', 51)],
    'SKU as a list' => ['sku', ['CBL-001']],
    'missing name' => ['name', ''],
    'long name' => ['name', str_repeat('a', 301)],
    'long description' => ['description', str_repeat('a', 301)],
    'missing unit code' => ['unit_code', ''],
    'unit in words' => ['unit_code', 'metre'],
    'unit code in small letters' => ['unit_code', 'mtr'],
    'unit code LHDN does not have' => ['unit_code', 'PCE'],
    'unit code as a list' => ['unit_code', ['MTR']],
    'missing price' => ['unit_price', ''],
    'price as a JSON number' => ['unit_price', 19.9],
    'negative price' => ['unit_price', '-0.0001'],
    'five decimals' => ['unit_price', '1.00001'],
    'price above the column' => ['unit_price', '100000000000'],
    'price in words' => ['unit_price', 'ten'],
    'price with a thousands comma' => ['unit_price', '1,000.00'],
    'price with an exponent' => ['unit_price', '1e3'],
    'missing tax rate' => ['default_tax_rate_id', ''],
    'tax rate that does not exist' => ['default_tax_rate_id', '01k00000000000000000missing'],
    'tax rate as a list' => ['default_tax_rate_id', ['a']],
    'missing classification' => ['classification_code', ''],
    'classification LHDN does not have' => ['classification_code', '046'],
    'missing track-stock flag' => ['track_stock', null],
    'negative reorder level' => ['reorder_level', '-1'],
    'reorder level as a JSON number' => ['reorder_level', 10],
    'reorder level with five decimals' => ['reorder_level', '1.00001'],
    'stock quantity, which arrives in M2' => ['stock_quantity', '5'],
    'company set by hand' => ['company_id', 'another-company'],
]);

test('every field must be sent', function (string $field) {
    $this->postJson($this->url, array_diff_key($this->product, [$field => true]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'sku', 'name', 'description', 'unit_code', 'unit_price',
    'default_tax_rate_id', 'classification_code', 'track_stock', 'reorder_level',
]);

test('a SKU can be used once in a company, whatever its capitals', function (string $sku) {
    productIn($this->company, ['sku' => 'CBL-001']);
    $other = productIn($this->company, ['sku' => 'OTHER']);

    $this->postJson($this->url, [...$this->product, 'sku' => $sku])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['sku' => 'The SKU has already been taken.']);
    $this->putJson("{$this->url}/{$other->id}", [...$this->product, 'sku' => $sku])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sku');
})->with(['CBL-001', 'cbl-001']);

test('a product keeps its own SKU when it is saved again', function () {
    $product = productIn($this->company, ['sku' => 'CBL-001']);

    $this->putJson("{$this->url}/{$product->id}", $this->product)->assertOk();
});

test('another company may use the same SKU', function () {
    productIn($this->otherCompany, ['sku' => 'CBL-001']);

    $this->postJson($this->url, $this->product)->assertCreated();
});

test('the database also refuses a second product with the same SKU', function () {
    productIn($this->company, ['sku' => 'CBL-001']);
    productIn($this->otherCompany, ['sku' => 'CBL-001']);

    expect(fn () => productIn($this->company, ['sku' => 'CBL-001']))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('a tax rate of another company is refused like one that does not exist', function () {
    $product = productIn($this->company);
    $body = fn (string $rateId): array => [...$this->product, 'default_tax_rate_id' => $rateId];
    $foreignId = taxRateIn($this->otherCompany)->id;
    $missingId = strtolower((string) Str::ulid());

    foreach ([['POST', $this->url], ['PUT', "{$this->url}/{$product->id}"]] as [$method, $url]) {
        $foreign = $this->json($method, $url, $body($foreignId))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('default_tax_rate_id');
        $missing = $this->json($method, $url, $body($missingId))->assertUnprocessable();

        expect($foreign->getContent())->toBe($missing->getContent());
    }
});

test('the database also refuses a tax rate of another company', function () {
    $foreignRate = taxRateIn($this->otherCompany);

    expect(fn () => productIn($this->company, ['default_tax_rate_id' => $foreignRate->id]))
        ->toThrow(QueryException::class, 'products_company_id_default_tax_rate_id_foreign');
});

test('the database also refuses negative amounts', function (string $column) {
    expect(fn () => productIn($this->company, [$column => '-1']))
        ->toThrow(QueryException::class, "products_{$column}_check");
})->with(['unit_price', 'reorder_level']);

test('lists products by name in pages, with the name of their tax rate', function () {
    $rate = taxRateIn($this->company, ['name' => 'Service Tax 8%']);
    foreach (range(1, 21) as $number) {
        productIn($this->company, [
            'name' => sprintf('Product %02d', $number), 'default_tax_rate_id' => $rate->id,
        ]);
    }

    $this->getJson($this->url)
        ->assertOk()
        ->assertJsonCount(20, 'data')
        ->assertJsonPath('data.0.name', 'Product 01')
        ->assertJsonPath('data.0.default_tax_rate', 'Service Tax 8%')
        ->assertJsonPath('data.0.default_tax_rate_id', $rate->id)
        ->assertJsonPath('data.0.classification_code', '022')
        ->assertJsonPath('meta.total', 21)
        ->assertJsonPath('meta.last_page', 2);
    $this->getJson("{$this->url}?page=2")
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Product 21');
});

test('the list needs the same number of queries for one product as for many', function () {
    $countQueries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($this->url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    productIn($this->company);
    // The first request also looks up the signed-in user, who is remembered after that.
    $countQueries();
    $forOne = $countQueries();
    productIn($this->company);
    productIn($this->company);

    expect($countQueries())->toBe($forOne);
});

test('finds products by part of their SKU or name', function (string $search, array $names) {
    productIn($this->company, ['sku' => 'AAA-1', 'name' => 'Paper 100%']);
    productIn($this->company, ['sku' => 'BBB_2', 'name' => 'Stapler']);
    productIn($this->otherCompany, ['sku' => 'AAA-1', 'name' => 'Secret paper']);

    $found = $this->getJson("{$this->url}?".http_build_query(['search' => $search]))->assertOk()->json('data.*.name');

    expect($found)->toBe($names);
})->with([
    'SKU, any capitals' => ['aaa', ['Paper 100%']],
    'name' => ['stap', ['Stapler']],
    'percent sign is not a wildcard' => ['%', ['Paper 100%']],
    'underscore is not a wildcard' => ['_', ['Stapler']],
    'nothing entered' => ['', ['Paper 100%', 'Stapler']],
    'product of another company' => ['Secret', []],
]);

test('rejects a search that is not text', function () {
    $this->getJson("{$this->url}?search[]=a")->assertUnprocessable()->assertJsonValidationErrors('search');
});

test('T-24: a product of another company looks like one that does not exist', function (string $method) {
    config(['app.debug' => false]);
    $foreign = productIn($this->otherCompany, ['name' => 'Secret product']);
    $missingId = strtolower((string) Str::ulid());

    $forbidden = $this->json($method, "{$this->url}/{$foreign->id}", $this->product)->assertNotFound();
    $missing = $this->json($method, "{$this->url}/{$missingId}", $this->product)->assertNotFound();

    expect(str_replace($foreign->id, 'ID', (string) $forbidden->getContent()))
        ->toBe(str_replace($missingId, 'ID', (string) $missing->getContent()));
    $this->assertDatabaseHas('products', ['id' => $foreign->id, 'name' => 'Secret product']);
})->with(['GET', 'PUT', 'DELETE']);

test('T-25: a product cannot be moved to another company', function () {
    $product = productIn($this->company);

    expect(fn () => currentCompany()->runFor(
        $this->company,
        fn () => $product->company()->associate($this->otherCompany)->save(),
    ))->toThrow(WrongCompanyException::class)
        ->and(DB::table('products')->value('company_id'))->toBe($this->company->id);
});

test('T-25: product queries only reach the current company', function () {
    $own = productIn($this->company);
    productIn($this->otherCompany);

    expect(currentCompany()->runFor($this->company, fn () => Product::pluck('id')->all()))->toBe([$own->id]);
});
