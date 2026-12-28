<?php

use App\Models\Company;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Not RefreshDatabase, because MySQL commits every change of a table at once.
uses(DatabaseTruncation::class);

afterAll(function () {
    RefreshDatabaseState::$migrated = false;
});

beforeEach(function () {
    $this->migration = require database_path('migrations/2026_12_28_000006_widen_company_details_for_encryption.php');
    $this->types = fn (): array => [
        collect(Schema::getColumns('companies'))->whereIn('name', ['tin', 'registration_number'])->pluck('type', 'name')->all(),
        collect(Schema::getColumns('sales_documents'))->firstWhere('name', 'company_snapshot')['type'],
        Schema::hasIndex('companies', 'companies_tin_index'),
    ];
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->invoice = issuedIn($this->company);
});

test('the migration cannot be undone while anything is still encrypted', function (string $table, string $column) {
    // Only one value is left.
    Artisan::call('company-details:encrypt', ['--database' => DB::connection()->getDatabaseName(), '--undo' => true]);
    DB::table($table)->update([$column => Crypt::encryptString('{"a": 1}')]);
    $types = ($this->types)();

    expect(fn () => $this->migration->down())->toThrow(RuntimeException::class, 'company-details:encrypt --undo')
        ->and(($this->types)())->toBe($types);
})->with([['companies', 'tin'], ['companies', 'registration_number'], ['sales_documents', 'company_snapshot']]);

test('the values survive the way there and back', function () {
    $database = DB::connection()->getDatabaseName();
    Artisan::call('company-details:encrypt', ['--database' => $database, '--undo' => true]);
    $this->migration->down();
    expect(($this->types)())->toBe([['tin' => 'varchar(14)', 'registration_number' => 'varchar(20)'], 'json', true]);
    $before = [DB::table('companies')->get()->all(), DB::table('sales_documents')->get()->all()];

    $this->migration->up();
    expect(($this->types)())->toBe([['tin' => 'varchar(512)', 'registration_number' => 'varchar(512)'], 'text', false]);
    expect(Artisan::call('company-details:encrypt', ['--database' => $database]))->toBe(0)
        ->and($this->company->fresh()->tin)->toBe(COMPANY_DETAILS['tin'])
        ->and(Artisan::call('company-details:encrypt', ['--database' => $database, '--undo' => true]))->toBe(0);
    $this->migration->down();

    expect([DB::table('companies')->get()->all(), DB::table('sales_documents')->get()->all()])->toEqual($before);
    $this->migration->up();
});
