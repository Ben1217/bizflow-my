<?php

use App\Models\Company;
use App\Models\SalesDocument;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Not RefreshDatabase, because MySQL commits every change of a table at once.
uses(DatabaseTruncation::class);

afterAll(function () {
    RefreshDatabaseState::$migrated = false;
});

const NOTE_COLUMNS = ['original_document_id', 'note_reason'];

const NOTE_LINE_COLUMNS = ['original_line_id', 'goods_returned'];

beforeEach(function () {
    $this->migration = require database_path('migrations/2026_12_30_000002_add_credit_notes_to_sales_documents.php');
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->invoice = validIn($this->company);
    // Copies a row of the invoice and changes it, past all rules of the app.
    $this->copy = function (string $table, string $id, array $changes): string {
        $new = (string) Str::ulid();
        DB::table($table)->insert([...(array) DB::table($table)->where('id', $id)->sole(), 'id' => $new, ...$changes]);

        return $new;
    };
    $this->note = fn (array $changes = []): string => ($this->copy)('sales_documents', $this->invoice->id, [
        'type' => 'credit_note', 'status' => 'not_sent', 'number' => 'CN-000001', 'issue_key' => null,
        'original_document_id' => $this->invoice->id, 'note_reason' => 'Damaged', ...$changes,
    ]);
    $this->lineId = DB::table('sales_document_lines')->value('id');
    $this->noteLine = fn (string $note, array $changes = []): string => ($this->copy)('sales_document_lines', $this->lineId, [
        'sales_document_id' => $note, 'original_line_id' => $this->lineId, 'goods_returned' => true, ...$changes,
    ]);
    $this->definitions = fn (): array => array_map(
        fn (string $table): string => ((array) DB::selectOne("SHOW CREATE TABLE {$table}"))['Create Table'], ['sales_documents', 'sales_document_lines'],
    );
    $this->rows = fn (): array => [
        DB::table('sales_documents')->get()->map(fn (stdClass $row): array => collect((array) $row)->except(NOTE_COLUMNS)->all())->all(),
        DB::table('sales_document_lines')->get()->map(fn (stdClass $row): array => collect((array) $row)->except(NOTE_LINE_COLUMNS)->all())->all(),
    ];
});

test('the migration goes up, down and up again, and changes no existing row', function () {
    [$definitions, $rows] = [($this->definitions)(), ($this->rows)()];

    $this->migration->down();
    expect(implode(($this->definitions)()))->not->toContain('original_document_id')->not->toContain('goods_returned')
        ->and(($this->rows)())->toBe($rows);

    $this->migration->up();
    expect(($this->definitions)())->toBe($definitions)->and(($this->rows)())->toBe($rows);
});

test('the migration cannot be undone while there is a credit note, and then changes nothing', function () {
    ($this->noteLine)(($this->note)());
    [$definitions, $rows] = [($this->definitions)(), ($this->rows)()];

    expect(fn () => $this->migration->down())->toThrow(RuntimeException::class, 'credit notes');

    expect(($this->definitions)())->toBe($definitions)->and(($this->rows)())->toBe($rows);
});

test('the database refuses a note without an invoice or a reason, and an invoice with one', function (array $changes) {
    expect(fn () => ($this->note)($changes))->toThrow(QueryException::class, 'sales_documents_note_check');
})->with([
    'no invoice' => [['original_document_id' => null]],
    'no reason' => [['note_reason' => null]],
    'an invoice' => [['type' => 'invoice']],
]);

test('the database refuses a note for an invoice or a line of another company', function () {
    $other = validIn(Company::factory()->create(COMPANY_DETAILS), ['document_uuid' => 'DOCUMENT2']);
    $otherLine = DB::table('sales_document_lines')->where('sales_document_id', $other->id)->value('id');

    expect(fn () => ($this->note)(['original_document_id' => $other->id]))->toThrow(QueryException::class, 'foreign key');
    $note = ($this->note)();
    expect(fn () => ($this->noteLine)($note, ['original_line_id' => $otherLine]))->toThrow(QueryException::class, 'foreign key');
});

test('the database refuses returned goods on a line that credits nothing', function () {
    $note = ($this->note)();

    expect(fn () => ($this->noteLine)($note, ['original_line_id' => null]))->toThrow(QueryException::class, 'sales_document_lines_returned_check');
});

test('a credited invoice still reads as before', function () {
    ($this->noteLine)(($this->note)());

    expect(currentCompany()->runFor($this->company, fn () => SalesDocument::query()->sole()->id))->toBe($this->invoice->id);
});
