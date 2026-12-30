<?php

use App\Models\Company;
use App\Models\SalesDocumentCorrection;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Not RefreshDatabase, because MySQL commits every change of a table at once.
uses(DatabaseTruncation::class);

afterAll(function () {
    RefreshDatabaseState::$migrated = false;
});

const CORRECTIONS = 'sales_document_corrections';

beforeEach(function () {
    $this->migration = require database_path('migrations/2026_12_29_000001_create_sales_document_corrections_table.php');
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->invoice = issuedIn($this->company);
    $this->correct = fn (array $values = []) => currentCompany()->runFor($this->company, fn () => (new SalesDocumentCorrection)->forceFill([
        'sales_document_id' => $this->invoice->id, 'user_id' => $this->invoice->created_by, 'version' => 2,
        'correction_key' => 'key-1', 'content' => ['notes' => null], ...$values,
    ])->save());
    $this->definition = fn (string $table): string => ((array) DB::selectOne("SHOW CREATE TABLE {$table}"))['Create Table'];
    $this->hasIndex = fn (): bool => Schema::hasIndex('stock_movements', ['company_id', 'note']);
    // Every table but the one of the corrections, with all of its rows.
    $this->rows = fn (): array => collect(Schema::getTableListing(schemaQualified: false))
        ->reject(CORRECTIONS)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->all()])->all();
});

test('the migration goes up, down and up again, and changes no existing row', function () {
    $tables = [($this->definition)(CORRECTIONS), ($this->definition)('stock_movements')];
    $rows = ($this->rows)();
    expect(($this->hasIndex)())->toBeTrue();

    $this->migration->down();
    expect(Schema::hasTable(CORRECTIONS))->toBeFalse()
        ->and(($this->hasIndex)())->toBeFalse()
        ->and(($this->rows)())->toEqual($rows);

    $this->migration->up();
    expect([($this->definition)(CORRECTIONS), ($this->definition)('stock_movements')])->toBe($tables)
        ->and(($this->rows)())->toEqual($rows);
});

test('the migration cannot be undone while there is a correction, and then changes nothing', function () {
    ($this->correct)();
    $tables = [($this->definition)(CORRECTIONS), ($this->definition)('stock_movements')];
    $corrections = DB::table(CORRECTIONS)->get()->all();
    $rows = ($this->rows)();

    expect(fn () => $this->migration->down())->toThrow(RuntimeException::class, 'corrected invoices');

    expect([($this->definition)(CORRECTIONS), ($this->definition)('stock_movements')])->toBe($tables)
        ->and(DB::table(CORRECTIONS)->get()->all())->toEqual($corrections)
        ->and(($this->rows)())->toEqual($rows);
});

test('the database refuses a key or a version that was already used', function (array $values) {
    ($this->correct)();

    expect(fn () => ($this->correct)($values))->toThrow(QueryException::class, 'Duplicate entry');
})->with(['key' => [['version' => 3]], 'version' => [['correction_key' => 'key-2']]]);

test('the database refuses a correction of an invoice of another company', function () {
    $other = Company::factory()->create();

    expect(fn () => currentCompany()->runFor($other, fn () => (new SalesDocumentCorrection)->forceFill([
        'sales_document_id' => $this->invoice->id, 'user_id' => User::factory()->create()->id, 'version' => 2,
        'correction_key' => 'key-1', 'content' => [],
    ])->save()))->toThrow(QueryException::class, 'foreign key');
});

test('a copy may be larger than 64 KB', function () {
    ($this->correct)(['content' => ['notes' => str_repeat('x', 200_000)]]);

    expect(currentCompany()->runFor($this->company, fn () => strlen(SalesDocumentCorrection::query()->sole()->content['notes'])))->toBe(200_000);
});
