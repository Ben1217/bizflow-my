<?php

use App\Models\Company;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Not RefreshDatabase, because MySQL commits every change of a table at once.
uses(DatabaseTruncation::class);

afterAll(function () {
    RefreshDatabaseState::$migrated = false;
});

test('older invoices get the version they were issued with, and are not picked up by the watchdog', function () {
    $company = Company::factory()->create(COMPANY_DETAILS);
    $issued = issuedIn($company);
    $draft = draftIn($company, ['version' => 5]);
    DB::table('sales_documents')->update(['updated_at' => '2026-01-01 00:00:00']);
    $migration = require database_path('migrations/2026_12_28_000004_add_issue_version_and_queue_times_to_sales_documents_table.php');

    $migration->down();
    expect(Schema::hasColumns('sales_documents', ['issue_version']))->toBeFalse();
    $migration->up();

    $this->assertDatabaseHas('sales_documents', [
        'id' => $issued->id, 'version' => 2, 'issue_version' => 1, 'queued_at' => null, 'resumed_at' => null, 'updated_at' => '2026-01-01 00:00:00',
    ]);
    $this->assertDatabaseHas('sales_documents', ['id' => $draft->id, 'version' => 5, 'issue_version' => null]);
});
