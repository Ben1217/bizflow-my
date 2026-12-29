<?php

use App\Models\Company;
use App\Models\SalesDocument;
use App\Models\SalesDocumentCorrection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
 * An issued invoice is locked. Only a correction may change it, and only the parts that LHDN could complain about.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    currentCompany()->set($this->company);
    $this->makeInvoice = function (string $status): SalesDocument {
        $invoice = issuedIn($this->company);
        $invoice->forceFill(['status' => $status])->save();

        return $invoice->fresh();
    };
    $this->invoice = ($this->makeInvoice)('invalid');
    $this->rows = fn (): array => [DB::table('sales_documents')->orderBy('id')->get()->all(), DB::table('sales_document_lines')->orderBy('id')->get()->all()];
    // Tries a change of the invoice and of its line, outside of any correction.
    $this->assertLocked = function (): void {
        $rows = ($this->rows)();
        expect(fn () => $this->invoice->fresh()->forceFill(['notes' => 'Changed'])->save())->toThrow(LogicException::class)
            ->and(fn () => $this->invoice->lines()->firstOrFail()->forceFill(['description' => 'Changed'])->save())->toThrow(LogicException::class)
            ->and(($this->rows)())->toEqual($rows);
    };
});

test('a correction may change the content of an invalid or rejected invoice', function (string $status) {
    $invoice = ($this->makeInvoice)($status);

    SalesDocument::whileCorrecting($invoice, function () use ($invoice): void {
        $invoice->forceFill(['notes' => 'Corrected', 'total_payable' => '90.00', 'customer_snapshot' => ['name' => 'New name']])->save();
        $invoice->lines()->firstOrFail()->forceFill(['description' => 'Corrected'])->save();
    });

    $saved = $invoice->fresh('lines');
    expect([$saved->notes, $saved->total_payable, $saved->customer_snapshot, $saved->lines[0]->description])
        ->toBe(['Corrected', '90.00', ['name' => 'New name'], 'Corrected']);
})->with(['invalid', 'rejected']);

test('without a correction the invoice is locked', function () {
    ($this->assertLocked)();
});

test('the lock is closed again after a success', function () {
    $result = SalesDocument::whileCorrecting($this->invoice, function (): string {
        $this->invoice->forceFill(['notes' => 'Corrected'])->save();

        return 'done';
    });

    expect($result)->toBe('done');
    ($this->assertLocked)();
});

test('the lock is closed again after an error', function (Throwable $error) {
    expect(fn () => SalesDocument::whileCorrecting($this->invoice, fn () => throw $error))->toThrow($error::class, 'Broken on purpose');

    ($this->assertLocked)();
})->with([
    'exception' => fn () => new RuntimeException('Broken on purpose'),
    'mistake in the code' => fn () => new TypeError('Broken on purpose'),
]);

test('the lock is closed again after a rollback', function () {
    $rows = ($this->rows)();

    expect(fn () => DB::transaction(fn () => SalesDocument::whileCorrecting($this->invoice, function (): void {
        $this->invoice->forceFill(['notes' => 'Corrected'])->save();
        $this->invoice->lines()->firstOrFail()->forceFill(['description' => 'Corrected'])->save();

        throw new RuntimeException('Broken on purpose');
    })))->toThrow(RuntimeException::class);

    expect(($this->rows)())->toEqual($rows);
    ($this->assertLocked)();
});

test('what identifies the invoice stays locked inside a correction', function (string $column, Closure $value) {
    $rows = ($this->rows)();

    SalesDocument::whileCorrecting($this->invoice, function () use ($column, $value): void {
        // Together with a change that is allowed, which must not let the other one through.
        expect(fn () => $this->invoice->fresh()->forceFill(['notes' => 'Corrected', $column => $value()])->save())->toThrow(LogicException::class);
    });

    expect(($this->rows)())->toEqual($rows);
})->with([
    'number' => ['number', fn () => 'INV-999999'],
    'issue date' => ['issue_date', fn () => '2020-01-01'],
    'issue key' => ['issue_key', fn () => 'another-key'],
    'issued version' => ['issue_version', fn () => 9],
    'company' => ['company_id', fn () => Company::factory()->create()->id],
    'creator' => ['created_by', fn () => User::factory()->create()->id],
    'time of creation' => ['created_at', fn () => '2020-01-01 00:00:00'],
]);

test('a correction opens only its own invoice', function () {
    $other = ($this->makeInvoice)('invalid');
    $rows = ($this->rows)();

    SalesDocument::whileCorrecting($this->invoice, function () use ($other): void {
        expect(fn () => $other->forceFill(['notes' => 'Changed'])->save())->toThrow(LogicException::class)
            ->and(fn () => $other->lines()->firstOrFail()->forceFill(['description' => 'Changed'])->save())->toThrow(LogicException::class)
            ->and(fn () => SalesDocument::whileCorrecting($other, fn () => null))->toThrow(LogicException::class);
        // Refusing the second one must not close the first.
        $this->invoice->forceFill(['notes' => null])->save();
    });

    expect(($this->rows)())->toEqual($rows);
    ($this->assertLocked)();
});

test('no other status can be corrected', function (string $status) {
    $invoice = ($this->makeInvoice)('queued');
    DB::table('sales_documents')->where('id', $invoice->id)->update(['status' => $status, 'cancelled_at' => $status === 'cancelled' ? now() : null]);
    $rows = ($this->rows)();

    SalesDocument::whileCorrecting($invoice, function () use ($invoice): void {
        expect(fn () => $invoice->fresh()->forceFill(['notes' => 'Changed'])->save())->toThrow(LogicException::class)
            // Changing the status with it does not help.
            ->and(fn () => $invoice->fresh()->forceFill(['notes' => 'Changed', 'status' => 'invalid'])->save())->toThrow(LogicException::class)
            ->and(fn () => $invoice->lines()->firstOrFail()->forceFill(['description' => 'Changed'])->save())->toThrow(LogicException::class);
    });

    expect(($this->rows)())->toEqual($rows);
})->with(['queued', 'needs_reconciliation', 'submitted', 'valid', 'cancelled']);

test('an invoice is not deleted inside a correction', function () {
    SalesDocument::whileCorrecting($this->invoice, function (): void {
        expect(fn () => $this->invoice->delete())->toThrow(LogicException::class);
    });

    $this->assertDatabaseHas('sales_documents', ['id' => $this->invoice->id]);
});

test('the saved copy of an older version is encrypted, and never changed or deleted', function () {
    $copy = (new SalesDocumentCorrection)->forceFill([
        'sales_document_id' => $this->invoice->id, 'user_id' => User::factory()->create()->id, 'version' => 2,
        'correction_key' => 'key-1', 'content' => ['notes' => 'Call Aminah'],
    ]);
    $copy->save();

    expect(DB::table('sales_document_corrections')->value('content'))->not->toContain('Aminah')
        ->and($copy->fresh()->content)->toBe(['notes' => 'Call Aminah'])
        ->and($copy->toArray())->not->toHaveKey('content')
        ->and(fn () => $copy->forceFill(['version' => 3])->save())->toThrow(LogicException::class)
        ->and(fn () => $copy->delete())->toThrow(LogicException::class);
    $this->assertDatabaseHas('sales_document_corrections', ['id' => $copy->id, 'version' => 2, 'company_id' => $this->company->id]);
});
