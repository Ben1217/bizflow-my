<?php

use App\Models\Company;
use App\Models\User;
use App\Tenancy\NoCurrentCompanyException;
use App\Tenancy\UnsafeCompanyQueryException;
use App\Tenancy\WrongCompanyException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ScopedRecord;

uses(RefreshDatabase::class);

// These Laravel methods skip global scopes or model events, so each one needs its own proof.

function storedRecord(string $id): ?stdClass
{
    return DB::table('company_members')->where('id', $id)->first();
}

/**
 * @return array<string, string>
 */
function newRow(Company $company): array
{
    return [
        'id' => strtolower((string) Str::ulid()),
        'company_id' => $company->id,
        'user_id' => User::factory()->create()->id,
        'role' => '1',
    ];
}

/**
 * @return array<string, array{Closure}>
 */
function recordWrites(): array
{
    return [
        'increment' => [fn (ScopedRecord $record) => $record->increment('role')],
        'decrement' => [fn (ScopedRecord $record) => $record->decrement('role')],
        'incrementEach' => [fn (ScopedRecord $record) => $record->incrementEach(['role' => 1])],
        'decrementEach' => [fn (ScopedRecord $record) => $record->decrementEach(['role' => 1])],
        'incrementQuietly' => [fn (ScopedRecord $record) => $record->incrementQuietly('role')],
        'decrementQuietly' => [fn (ScopedRecord $record) => $record->decrementQuietly('role')],
        'saveQuietly' => [fn (ScopedRecord $record) => $record->fill(['role' => '9'])->saveQuietly()],
        'updateQuietly' => [fn (ScopedRecord $record) => $record->updateQuietly(['role' => '9'])],
        'deleteQuietly' => [fn (ScopedRecord $record) => $record->deleteQuietly()],
    ];
}

/**
 * @return array<string, array{Closure}>
 */
function unsafeQueries(): array
{
    $columns = ['id', 'company_id', 'user_id', 'role'];

    return [
        // Only pretended, because MySQL cannot roll back a truncate.
        'truncate' => [fn () => DB::pretend(fn () => ScopedRecord::query()->truncate())],
        'updateOrInsert' => [fn (string $id) => ScopedRecord::query()->updateOrInsert(['id' => $id], ['role' => '9'])],
        'upsert' => [fn (string $id) => ScopedRecord::upsert([(array) storedRecord($id)], ['id'], ['role' => '9'])],
        'insertUsing' => [fn () => ScopedRecord::query()->insertUsing(
            $columns, DB::table('company_members')->select($columns)->whereRaw('1 = 0'),
        )],
        'insertOrIgnoreUsing' => [fn () => ScopedRecord::query()->insertOrIgnoreUsing(
            $columns, DB::table('company_members')->select($columns)->whereRaw('1 = 0'),
        )],
    ];
}

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->otherCompany = Company::factory()->create();
    $recordId = recordIn($this->company)->id;
    $otherRecordId = recordIn($this->otherCompany)->id;
    // A number, so that it can be incremented.
    DB::table('company_members')->update(['role' => '5']);
    $this->record = ScopedRecord::withoutGlobalScopes()->findOrFail($recordId);
    $this->otherRecord = ScopedRecord::withoutGlobalScopes()->findOrFail($otherRecordId);
});

test('T-25: a loaded record of another company cannot be changed', function (Closure $write) {
    currentCompany()->set($this->company);
    $before = storedRecord($this->otherRecord->id);

    expect(fn () => $write($this->otherRecord))->toThrow(WrongCompanyException::class)
        ->and(storedRecord($this->otherRecord->id))->toEqual($before);
})->with(recordWrites());

test('T-25: a loaded record cannot be changed when no company is set', function (Closure $write) {
    $before = storedRecord($this->record->id);

    expect(fn () => $write($this->record))->toThrow(NoCurrentCompanyException::class)
        ->and(storedRecord($this->record->id))->toEqual($before);
})->with(recordWrites());

test('T-25: a record of the current company can still be changed', function (Closure $write) {
    currentCompany()->set($this->company);
    $before = storedRecord($this->record->id);

    $write($this->record);

    expect(storedRecord($this->record->id))->not->toEqual($before);
})->with(recordWrites());

test('T-25: a record with a forged company_id in memory is still not reachable', function () {
    currentCompany()->set($this->company);
    $forged = (new ScopedRecord)->newFromBuilder([
        'id' => $this->otherRecord->id, 'company_id' => $this->company->id, 'role' => '5',
    ]);

    $forged->updateQuietly(['role' => '9']);
    $forged->deleteQuietly();

    expect(storedRecord($this->otherRecord->id)?->role)->toBe('5');
});

test('T-25: forceDelete on a query only reaches the current company', function () {
    currentCompany()->set($this->company);

    expect(ScopedRecord::query()->forceDelete())->toBe(1)
        ->and(storedRecord($this->record->id))->toBeNull()
        ->and(storedRecord($this->otherRecord->id))->not->toBeNull();
});

test('T-25: forceDelete on a query throws when no company is set', function () {
    expect(fn () => ScopedRecord::query()->forceDelete())->toThrow(NoCurrentCompanyException::class)
        ->and(DB::table('company_members')->count())->toBe(2);
});

test('T-25: queries that cannot be limited to a company are refused', function (Closure $query) {
    $before = DB::table('company_members')->orderBy('id')->get();

    expect(fn () => $query($this->otherRecord->id))->toThrow(UnsafeCompanyQueryException::class);
    currentCompany()->set($this->company);
    expect(fn () => $query($this->otherRecord->id))->toThrow(UnsafeCompanyQueryException::class)
        ->and(DB::table('company_members')->orderBy('id')->get())->toEqual($before);
})->with(unsafeQueries());

test('T-25: rows cannot be inserted into another company', function (Closure $insert) {
    currentCompany()->set($this->company);
    $own = newRow($this->company);
    $foreign = newRow($this->otherCompany);

    expect(fn () => $insert($own, $foreign))->toThrow(WrongCompanyException::class)
        ->and(DB::table('company_members')->count())->toBe(2);
})->with([
    'insert' => [fn (array $own, array $foreign) => ScopedRecord::insert($foreign)],
    'insert of several rows' => [fn (array $own, array $foreign) => ScopedRecord::insert([$own, $foreign])],
    'insert without a company' => [fn (array $own) => ScopedRecord::insert(array_diff_key($own, ['company_id' => 1]))],
    'insertGetId' => [fn (array $own, array $foreign) => ScopedRecord::insertGetId($foreign)],
    'insertOrIgnore' => [fn (array $own, array $foreign) => ScopedRecord::insertOrIgnore([$own, $foreign])],
    'fillAndInsert' => [fn (array $own, array $foreign) => ScopedRecord::fillAndInsert([$foreign])],
    'saveQuietly' => [fn (array $own, array $foreign) => (new ScopedRecord($foreign))->saveQuietly()],
]);

test('T-25: rows can be inserted into the current company', function () {
    currentCompany()->set($this->company);

    ScopedRecord::insert([newRow($this->company), newRow($this->company)]);
    ScopedRecord::insertOrIgnore(newRow($this->company));
    (new ScopedRecord(newRow($this->company)))->saveQuietly();
    ScopedRecord::updateOrCreate(['id' => $this->record->id], ['role' => '9']);

    expect(ScopedRecord::count())->toBe(5)
        ->and(storedRecord($this->record->id)?->role)->toBe('9');
});

test('T-25: a bulk update cannot move records to another company', function (Closure $update) {
    currentCompany()->set($this->company);

    expect(fn () => $update($this->otherCompany->id))->toThrow(WrongCompanyException::class)
        ->and(storedRecord($this->record->id)?->company_id)->toBe($this->company->id);
})->with([
    'update' => [fn (string $id) => ScopedRecord::query()->update(['company_id' => $id])],
    'qualified column' => [fn (string $id) => ScopedRecord::query()->update(['company_members.company_id' => $id])],
    'capital letters' => [fn (string $id) => ScopedRecord::query()->update(['COMPANY_ID' => $id])],
    'increment' => [fn (string $id) => ScopedRecord::query()->increment('role', 1, ['company_id' => $id])],
    'decrementEach' => [fn (string $id) => ScopedRecord::query()->decrementEach(['role' => 1], ['company_id' => $id])],
]);

test('T-25: bulk updates of other columns keep working', function () {
    currentCompany()->set($this->company);

    ScopedRecord::query()->update(['role' => '7', 'company_id' => $this->company->id]);
    ScopedRecord::query()->increment('role');

    expect(storedRecord($this->record->id)?->role)->toBe('8')
        ->and(storedRecord($this->otherRecord->id)?->role)->toBe('5');
});

test('T-25: a record of another company cannot be reloaded', function () {
    currentCompany()->set($this->company);

    expect($this->otherRecord->fresh())->toBeNull()
        ->and(fn () => $this->otherRecord->refresh())->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->otherRecord->refreshForUpdate())->toThrow(ModelNotFoundException::class)
        ->and($this->record->fresh()?->id)->toBe($this->record->id)
        ->and($this->record->refresh()->id)->toBe($this->record->id);
});

test('T-25: a record cannot be reloaded when no company is set', function () {
    expect(fn () => $this->record->fresh())->toThrow(NoCurrentCompanyException::class)
        ->and(fn () => $this->record->refresh())->toThrow(NoCurrentCompanyException::class);
});

test('T-25: an "or" inside whereRaw cannot escape the scope', function () {
    currentCompany()->set($this->company);

    $ids = ScopedRecord::whereRaw('id = ? or id = ?', [$this->otherRecord->id, $this->record->id])->pluck('id');

    expect($ids->all())->toBe([$this->record->id]);
});
