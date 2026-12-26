<?php

use App\Actions\ChangeStock;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\StockReason;
use App\Models\Company;
use App\Models\Product;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\User;
use App\Stock\StockChangeRefusedException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function changeStock(Company $company, Product $product, StockReason $reason, string $quantity): StockMovement
{
    return currentCompany()->runFor(
        $company,
        fn (): StockMovement => app(ChangeStock::class)->handle($product, $reason, $quantity, note: null, user: null),
    );
}

function stockLevel(Product $product): ?string
{
    return DB::table('stock_levels')->where('product_id', $product->id)->value('quantity');
}

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function adjustment(array $changes = []): array
{
    return ['reason' => 'receipt', 'quantity' => '5', 'note' => null, ...$changes];
}

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create();
    $this->otherCompany = Company::factory()->create();
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL, 'name' => 'Demo Owner']);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->product = productIn($this->company, ['name' => 'Cable', 'sku' => 'CBL', 'track_stock' => true]);
    $this->stockUrl = "/api/companies/{$this->company->id}/stock";
    $this->url = "/api/companies/{$this->company->id}/products/{$this->product->id}/stock-movements";
});

test('each reason changes the stock in its own way', function (string $reason, string $quantity, string $change, string $after) {
    changeStock($this->company, $this->product, StockReason::OpeningBalance, '10');

    $response = $this->postJson($this->url, adjustment(['reason' => $reason, 'quantity' => $quantity, 'note' => 'Shelf 3']))
        ->assertCreated();

    $response->assertExactJson(['data' => [
        'id' => $response->json('data.id'),
        'reason' => $reason,
        'quantity' => $change,
        'level_after' => $after,
        'note' => 'Shelf 3',
        'user' => 'Demo Owner',
        'created_at' => $response->json('data.created_at'),
    ]]);
    expect(stockLevel($this->product))->toBe($after);
    $this->assertDatabaseHas('stock_movements', ['id' => $response->json('data.id'),
        'company_id' => $this->company->id, 'product_id' => $this->product->id, 'user_id' => $this->user->id]);
})->with([
    'receipt adds' => ['receipt', '2.5', '2.5000', '12.5000'],
    'damage subtracts' => ['damage', '2.5', '-2.5000', '7.5000'],
    'damage of everything' => ['damage', '10', '-10.0000', '0.0000'],
    'stocktake found less' => ['stocktake', '8', '-2.0000', '8.0000'],
    'stocktake found more' => ['stocktake', '10.0001', '0.0001', '10.0001'],
    'stocktake found nothing' => ['stocktake', '0', '-10.0000', '0.0000'],
    'stocktake found the same' => ['stocktake', '10', '0.0000', '10.0000'],
]);

test('the first change creates the level', function (string $reason) {
    $this->postJson($this->url, adjustment(['reason' => $reason, 'quantity' => '7']))
        ->assertCreated()
        ->assertJsonPath('data.level_after', '7.0000');

    expect(stockLevel($this->product))->toBe('7.0000');
})->with(['opening_balance', 'stocktake', 'receipt']);

test('an opening balance is only possible before any other change', function () {
    changeStock($this->company, $this->product, StockReason::Receipt, '3');

    $this->postJson($this->url, adjustment(['reason' => 'opening_balance']))
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors(['reason' => 'This product already has stock history. Use a stocktake to correct it.']);

    expect(stockLevel($this->product))->toBe('3.0000')
        ->and(DB::table('stock_movements')->count())->toBe(1);
});

test('stock cannot go below zero', function () {
    changeStock($this->company, $this->product, StockReason::OpeningBalance, '3.5');

    $this->postJson($this->url, adjustment(['reason' => 'damage', 'quantity' => '3.5001']))
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors(['quantity' => 'There is not enough stock. The current level is 3.5.']);

    expect(stockLevel($this->product))->toBe('3.5000')
        ->and(DB::table('stock_movements')->count())->toBe(1);
});

test('stock can go below zero when the company allows it', function () {
    $this->company->update(['allow_negative_stock' => true]);

    $this->postJson($this->url, adjustment(['reason' => 'damage', 'quantity' => '2']))
        ->assertCreated()
        ->assertJsonPath('data.level_after', '-2.0000');
});

test('negative stock can still be brought closer to zero after the setting is switched off', function () {
    $this->company->update(['allow_negative_stock' => true]);
    changeStock($this->company, $this->product, StockReason::Damage, '5');
    $this->company->update(['allow_negative_stock' => false]);

    $this->postJson($this->url, adjustment(['quantity' => '2']))
        ->assertCreated()
        ->assertJsonPath('data.level_after', '-3.0000');
    $this->postJson($this->url, adjustment(['reason' => 'damage', 'quantity' => '1']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['quantity' => 'There is not enough stock. The current level is -3.']);
});

test('a product that does not track stock is refused', function () {
    $this->product->track_stock = false;
    currentCompany()->runFor($this->company, fn () => $this->product->save());

    $this->postJson($this->url, adjustment())
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors(['quantity' => 'This product does not track stock.']);

    $this->assertDatabaseEmpty('stock_movements');
    $this->assertDatabaseEmpty('stock_levels');
});

test('rejects an invalid field and changes nothing', function (string $field, mixed $value) {
    $this->postJson($this->url, adjustment([$field => $value]))
        ->assertUnprocessable()
        ->assertOnlyJsonValidationErrors($field);

    $this->assertDatabaseEmpty('stock_movements');
})->with([
    'missing reason' => ['reason', null],
    'unknown reason' => ['reason', 'theft'],
    'a sale, which only an invoice can make' => ['reason', 'sale'],
    'missing quantity' => ['quantity', null],
    'zero' => ['quantity', '0'],
    'negative' => ['quantity', '-1'],
    'five decimals' => ['quantity', '1.00001'],
    'JSON number' => ['quantity', 1.5],
    'words' => ['quantity', 'ten'],
    'scientific notation' => ['quantity', '1e3'],
    'too large' => ['quantity', '100000000000'],
    'long note' => ['note', str_repeat('a', 301)],
    'unknown field' => ['level_after', '99'],
]);

test('accepts every way of writing a number that the rules allow', function (string $quantity, string $level) {
    $this->postJson($this->url, adjustment(['quantity' => $quantity]))
        ->assertCreated()
        ->assertJsonPath('data.level_after', $level);
})->with([['.5', '0.5000'], ['5.', '5.0000'], ['+5', '5.0000'], ['007', '7.0000']]);

test('the movements always add up to the level', function () {
    $this->company->update(['allow_negative_stock' => true]);
    foreach ([['opening_balance', '10.1'], ['damage', '0.3333'], ['receipt', '4.0001'], ['stocktake', '12'], ['damage', '20'], ['receipt', '0.0001']] as [$reason, $quantity]) {
        $this->postJson($this->url, adjustment(['reason' => $reason, 'quantity' => $quantity]))->assertCreated();
    }

    expect(stockLevel($this->product))->toBe('-7.9999')
        ->and(DB::table('stock_movements')->where('product_id', $this->product->id)->sum('quantity'))->toBe('-7.9999');
});

test('a failure halfway leaves neither a movement nor a level', function () {
    StockMovement::created(fn () => throw new RuntimeException('Forced failure'));

    expect(fn () => changeStock($this->company, $this->product, StockReason::Receipt, '5'))
        ->toThrow(RuntimeException::class, 'Forced failure');

    $this->assertDatabaseEmpty('stock_movements');
    $this->assertDatabaseEmpty('stock_levels');
});

test('a movement cannot be changed or deleted', function (Closure $write) {
    $movement = changeStock($this->company, $this->product, StockReason::Receipt, '5');

    expect(fn () => currentCompany()->runFor($this->company, fn () => $write($movement)))
        ->toThrow(LogicException::class, 'Stock movements are never changed or deleted.');

    $this->assertDatabaseHas('stock_movements', ['id' => $movement->id, 'quantity' => '5.0000']);
})->with([
    'change' => [fn (StockMovement $movement) => $movement->forceFill(['quantity' => '9'])->save()],
    'delete' => [fn (StockMovement $movement) => $movement->delete()],
]);

test('shows the history of a product, newest first, in pages', function () {
    foreach (range(1, 21) as $quantity) {
        changeStock($this->company, $this->product, StockReason::Stocktake, (string) $quantity);
    }
    changeStock($this->company, productIn($this->company, ['track_stock' => true]), StockReason::Receipt, '99');

    $this->getJson($this->url)
        ->assertOk()
        ->assertJsonCount(20, 'data')
        ->assertJsonPath('data.0.level_after', '21.0000')
        ->assertJsonPath('data.1.level_after', '20.0000')
        ->assertJsonPath('data.0.user', null)
        ->assertJsonPath('meta.total', 21)
        ->assertJsonPath('stock_level', '21.0000');
    $this->getJson("{$this->url}?page=2")->assertOk()->assertJsonPath('data.0.level_after', '1.0000');
});

test('a product without history has a level of 0', function () {
    $this->getJson($this->url)
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('stock_level', '0.0000');
});

test('lists the stock of products that track it, by name', function () {
    $empty = productIn($this->company, ['name' => 'Adapter', 'track_stock' => true, 'reorder_level' => '3']);
    productIn($this->company, ['name' => 'Installation', 'track_stock' => false]);
    productIn($this->otherCompany, ['name' => 'Secret', 'track_stock' => true]);
    changeStock($this->company, $this->product, StockReason::Receipt, '4.5');

    $this->getJson($this->stockUrl)
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data', [
            ['id' => $empty->id, 'sku' => $empty->sku, 'name' => 'Adapter', 'unit_code' => 'C62',
                'reorder_level' => '3.0000', 'stock_level' => '0.0000', 'has_stock_history' => false],
            ['id' => $this->product->id, 'sku' => 'CBL', 'name' => 'Cable', 'unit_code' => 'C62',
                'reorder_level' => null, 'stock_level' => '4.5000', 'has_stock_history' => true],
        ]);
});

test('searches the stock by SKU or name, and takes % and _ literally', function (string $search, int $found) {
    productIn($this->company, ['name' => '50% wool', 'sku' => 'W_1', 'track_stock' => true]);

    $this->getJson("{$this->stockUrl}?search=".urlencode($search))->assertOk()->assertJsonCount($found, 'data');
})->with([['cbl', 1], ['wool', 1], ['%', 1], ['_', 1], ['nothing', 0]]);

test('a product with stock history cannot be deleted', function () {
    $productUrl = "/api/companies/{$this->company->id}/products/{$this->product->id}";
    changeStock($this->company, $this->product, StockReason::Receipt, '1');

    $this->deleteJson($productUrl)
        ->assertConflict()
        ->assertExactJson(['message' => 'This product has stock history or is on an invoice, so it cannot be deleted.']);

    $this->assertDatabaseHas('products', ['id' => $this->product->id]);
    $this->assertDatabaseCount('stock_movements', 1);
});

test('the database also refuses stock of a product of another company', function (string $table, array $columns) {
    $foreign = productIn($this->otherCompany, ['track_stock' => true]);

    expect(fn () => DB::table($table)->insert(['id' => strtolower((string) Str::ulid()),
        'company_id' => $this->company->id, 'product_id' => $foreign->id, 'quantity' => '1', ...$columns]))
        ->toThrow(QueryException::class, "{$table}_company_id_product_id_foreign");
})->with([
    'level' => ['stock_levels', []],
    'movement' => ['stock_movements', ['reason' => 'receipt', 'level_after' => '1', 'created_at' => '2026-12-25 00:00:00']],
]);

test('the database also refuses a movement of 0, except for a stocktake', function () {
    $row = fn (string $reason): array => ['id' => strtolower((string) Str::ulid()), 'company_id' => $this->company->id,
        'product_id' => $this->product->id, 'quantity' => '0', 'reason' => $reason, 'level_after' => '0',
        'created_at' => '2026-12-25 00:00:00'];

    expect(DB::table('stock_movements')->insert($row('stocktake')))->toBeTrue()
        ->and(fn () => DB::table('stock_movements')->insert($row('receipt')))
        ->toThrow(QueryException::class, 'stock_movements_quantity_check');
});

test('the database keeps one level for each product', function () {
    changeStock($this->company, $this->product, StockReason::Receipt, '1');

    expect(fn () => DB::table('stock_levels')->insert(['id' => strtolower((string) Str::ulid()),
        'company_id' => $this->company->id, 'product_id' => $this->product->id, 'quantity' => '1']))
        ->toThrow(QueryException::class, 'stock_levels_company_id_product_id_unique');
});

test('T-24: stock of another company looks like stock that does not exist', function (string $method) {
    config(['app.debug' => false]);
    $foreign = productIn($this->otherCompany, ['track_stock' => true]);
    $missingId = strtolower((string) Str::ulid());
    $url = fn (string $id): string => "/api/companies/{$this->company->id}/products/{$id}/stock-movements";

    $forbidden = $this->json($method, $url($foreign->id), adjustment())->assertNotFound();
    $missing = $this->json($method, $url($missingId), adjustment())->assertNotFound();

    expect(str_replace($foreign->id, 'ID', (string) $forbidden->getContent()))
        ->toBe(str_replace($missingId, 'ID', (string) $missing->getContent()));
    $this->assertDatabaseEmpty('stock_movements');
})->with(['GET', 'POST']);

test('T-25: stock of another company cannot be read or changed', function () {
    $foreign = productIn($this->otherCompany, ['track_stock' => true]);
    changeStock($this->otherCompany, $foreign, StockReason::Receipt, '5');

    currentCompany()->runFor($this->company, function (): void {
        expect(StockLevel::count())->toBe(0)->and(StockMovement::count())->toBe(0);
    });
    expect(fn () => changeStock($this->company, $foreign, StockReason::Receipt, '1'))
        ->toThrow(ModelNotFoundException::class)
        ->and(stockLevel($foreign))->toBe('5.0000');
});

test('the refusal names the field, for callers other than the form', function () {
    try {
        changeStock($this->company, $this->product, StockReason::Damage, '1');
        $this->fail('The change was not refused.');
    } catch (StockChangeRefusedException $exception) {
        expect($exception->field)->toBe('quantity')
            ->and($exception->getMessage())->toBe('There is not enough stock. The current level is 0.');
    }
});
