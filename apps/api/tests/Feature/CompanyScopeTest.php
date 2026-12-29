<?php

use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\User;
use App\Tenancy\NoCurrentCompanyException;
use App\Tenancy\WrongCompanyException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Models\Nested\UnscopedRecord;
use Tests\Support\CountCustomers;
use Tests\Support\ScopedRecord;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->otherCompany = Company::factory()->create();
    $this->record = recordIn($this->company);
    $this->otherRecord = recordIn($this->otherCompany);
});

test('T-25: reads only reach the current company', function () {
    currentCompany()->set($this->company);

    expect(ScopedRecord::pluck('id')->all())->toBe([$this->record->id])
        ->and(ScopedRecord::count())->toBe(1)
        ->and(ScopedRecord::find($this->otherRecord->id))->toBeNull()
        ->and(ScopedRecord::where('id', $this->otherRecord->id)->exists())->toBeFalse();
});

test('T-25: an "or" condition cannot escape the scope', function () {
    currentCompany()->set($this->company);

    $ids = ScopedRecord::where('id', $this->record->id)->orWhere('id', $this->otherRecord->id)->pluck('id');

    expect($ids->all())->toBe([$this->record->id]);
});

test('T-25: bulk updates and deletes only reach the current company', function () {
    currentCompany()->set($this->company);

    expect(ScopedRecord::query()->update(['role' => 'changed']))->toBe(1)
        ->and(CompanyMember::findOrFail($this->otherRecord->id)->getRawOriginal('role'))->toBe('owner')
        ->and(ScopedRecord::query()->delete())->toBe(1)
        ->and(CompanyMember::pluck('id')->all())->toBe([$this->otherRecord->id]);
});

test('T-25: every query throws when no company is set', function (Closure $query) {
    expect($query)->toThrow(NoCurrentCompanyException::class);
})->with([
    'list' => [fn () => ScopedRecord::all()],
    'count' => [fn () => ScopedRecord::count()],
    'find' => [fn () => ScopedRecord::find('any')],
    'update' => [fn () => ScopedRecord::query()->update(['role' => 'changed'])],
    'delete' => [fn () => ScopedRecord::query()->delete()],
    'create' => [fn () => ScopedRecord::create(['role' => 'owner'])],
]);

test('T-25: a new record belongs to the current company', function () {
    currentCompany()->set($this->company);

    $record = ScopedRecord::create(['user_id' => User::factory()->create()->id, 'role' => 'owner']);

    expect($record->fresh()?->company_id)->toBe($this->company->id);
});

test('T-25: a record of another company cannot be created, saved or deleted', function () {
    currentCompany()->set($this->company);
    $userId = User::factory()->create()->id;
    $foreign = ['user_id' => $userId, 'role' => 'owner', 'company_id' => $this->otherCompany->id];

    expect(fn () => ScopedRecord::create($foreign))->toThrow(WrongCompanyException::class)
        ->and(fn () => $this->otherRecord->update(['role' => 'changed']))->toThrow(WrongCompanyException::class)
        ->and(fn () => $this->otherRecord->delete())->toThrow(WrongCompanyException::class)
        ->and(fn () => $this->otherRecord->update(['company_id' => $this->company->id]))
        ->toThrow(WrongCompanyException::class)
        ->and(fn () => $this->record->update(['company_id' => $this->otherCompany->id]))
        ->toThrow(WrongCompanyException::class)
        ->and(CompanyMember::count())->toBe(2);
});

test('T-25: a company route sets the company, and the next request starts without one', function () {
    Route::middleware(['api', 'auth', 'company'])
        ->get('/api/companies/{company}/scoped-records', fn () => ScopedRecord::pluck('id'));
    $user = User::findOrFail($this->record->user_id);

    $this->actingAs($user)
        ->getJson("/api/companies/{$this->company->id}/scoped-records")
        ->assertOk()
        ->assertExactJson([$this->record->id]);

    expect(fn () => currentCompany()->get())->toThrow(NoCurrentCompanyException::class);
});

test('T-25: the company is cleared after a request that fails', function () {
    Route::middleware(['api', 'auth', 'company'])
        ->get('/api/companies/{company}/broken', fn () => throw new RuntimeException('Broken on purpose'));

    $this->actingAs(User::findOrFail($this->record->user_id))
        ->getJson("/api/companies/{$this->company->id}/broken")
        ->assertInternalServerError();

    expect(fn () => currentCompany()->get())->toThrow(NoCurrentCompanyException::class);
});

test('T-25: a job that queries without a company throws, also right after a job that had one', function () {
    customerIn($this->company);
    CountCustomers::$counts = [];
    $failures = [];
    Event::listen(function (JobFailed $event) use (&$failures): void {
        $failures[] = $event->exception::class;
    });
    CountCustomers::dispatch($this->company->id)->onConnection('database');
    CountCustomers::dispatch(null)->onConnection('database');

    // One worker runs both, as Horizon does.
    $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--tries' => 1])->assertSuccessful();

    expect(CountCustomers::$counts)->toBe([1])->and($failures)->toBe([NoCurrentCompanyException::class]);
});

test('T-25: every model with a company_id column uses the scope', function () {
    // The membership decides who may enter a company, so it is read before a company is set.
    $unscoped = array_diff(unscopedCompanyModels(app_path('Models'), 'App\\Models'), [CompanyMember::class]);

    expect(array_values($unscoped))->toBe([]);
});

test('T-25: the model check also finds a model in a subfolder', function () {
    expect(unscopedCompanyModels(base_path('tests/Fixtures/Models'), 'Tests\\Fixtures\\Models'))
        ->toBe([UnscopedRecord::class]);
});

test('T-25: every table with a company_id column has a model', function () {
    $modelTables = collect(modelsIn(app_path('Models'), 'App\\Models'))
        ->map(fn (string $class): string => (new $class)->getTable());

    $companyTables = collect(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false))
        ->filter(fn (string $table): bool => Schema::hasColumn($table, 'company_id'));

    // Without a model, a table is only reachable through DB::table(), which no scope protects.
    expect($companyTables)->toContain('company_members')
        ->and($companyTables->diff($modelTables)->values()->all())->toBe([]);
});
