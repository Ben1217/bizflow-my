<?php

use App\Auth\DevelopmentActor;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SecondCompanySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function demoCompany(): Company
{
    return User::where('email', DevelopmentActor::EMAIL)->firstOrFail()->companies()->sole();
}

test('seeds one company with a few customers and 30 products', function () {
    $this->seed(DatabaseSeeder::class);

    expect(Company::count())->toBe(1)
        ->and(DB::table('customers')->where('company_id', demoCompany()->id)->count())->toBe(5)
        ->and(DB::table('products')->where('company_id', demoCompany()->id)->count())->toBe(30);
});

test('seeding again adds nothing and keeps changes', function () {
    $this->seed(DatabaseSeeder::class);
    currentCompany()->runFor(demoCompany(), function (): void {
        Product::query()->firstOrFail()->update(['name' => 'Changed by hand']);
        Customer::query()->firstOrFail()->delete();
    });

    $this->seed(DatabaseSeeder::class);

    expect(DB::table('products')->count())->toBe(30)
        ->and(DB::table('products')->where('name', 'Changed by hand')->count())->toBe(1)
        ->and(DB::table('customers')->count())->toBe(4);
});

test('demo data stays out of other companies', function () {
    $this->seed(SecondCompanySeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(DB::table('products')->distinct()->pluck('company_id')->all())->toBe([demoCompany()->id])
        ->and(DB::table('customers')->distinct()->pluck('company_id')->all())->toBe([demoCompany()->id]);
});

test('demo products also work when the default tax rates were deleted', function () {
    $this->seed(DatabaseSeeder::class);
    DB::table('stock_movements')->delete();
    DB::table('stock_levels')->delete();
    DB::table('products')->delete();
    DB::table('tax_rates')->delete();
    taxRateIn(demoCompany(), ['name' => 'Own rate']);

    $this->seed(DatabaseSeeder::class);

    expect(DB::table('products')->count())->toBe(30)
        ->and(DB::table('tax_rates')->where('name', 'Own rate')->count())->toBe(1);
});

test('every demo product that tracks stock has an opening balance', function () {
    $this->seed(DatabaseSeeder::class);

    $tracked = DB::table('products')->where('track_stock', true)->pluck('id')->sort()->values()->all();
    expect($tracked)->toHaveCount(22)
        ->and(DB::table('stock_movements')->where('reason', 'opening_balance')->pluck('product_id')->sort()->values()->all())
        ->toBe($tracked)
        ->and(DB::table('stock_levels')->where('quantity', '>', 0)->count())->toBe(22);
});

test('seeding again keeps the stock, and only fills demo products without history', function () {
    $this->seed(DatabaseSeeder::class);
    $changed = DB::table('products')->where('sku', 'PEN-BLU')->value('id');
    DB::table('stock_levels')->where('product_id', $changed)->update(['quantity' => '1']);
    $emptied = DB::table('products')->where('sku', 'PEN-BLK')->value('id');
    DB::table('stock_movements')->where('product_id', $emptied)->delete();
    DB::table('stock_levels')->where('product_id', $emptied)->delete();
    $own = productIn(demoCompany(), ['sku' => 'OWN-1', 'track_stock' => true]);

    $this->seed(DatabaseSeeder::class);

    expect(DB::table('stock_levels')->where('product_id', $changed)->value('quantity'))->toBe('1.0000')
        ->and(DB::table('stock_levels')->where('product_id', $emptied)->exists())->toBeTrue()
        ->and(DB::table('stock_levels')->where('product_id', $own->id)->exists())->toBeFalse()
        ->and(DB::table('stock_movements')->count())->toBe(22);
});

test('every demo record could also be saved through its form', function (string $records) {
    $this->seed(DatabaseSeeder::class);
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $url = '/api/companies/'.demoCompany()->id."/{$records}";

    $ids = DB::table($records)->pluck('id');
    $onlyShown = array_flip(['id', 'tin_status', 'tin_checked_at', 'tin_advice', 'tin_check_obstacle']);

    expect($ids)->not->toBeEmpty();
    foreach ($ids as $id) {
        $record = $this->getJson("{$url}/{$id}")->assertOk()->json('data');
        $this->putJson("{$url}/{$id}", array_diff_key($record, $onlyShown))->assertOk();
    }
})->with(['customers', 'products']);
