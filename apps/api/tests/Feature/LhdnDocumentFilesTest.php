<?php

use App\Actions\CreateCreditNote;
use App\Actions\CreateDebitNote;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\Models\User;
use App\MyInvois\InvoiceDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->travelTo('2026-12-27 02:00:00');
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    $rate = taxRateIn($this->company, ['name' => 'Service tax', 'tax_type_code' => '02', 'percentage' => '8.00']);
    $this->exempt = taxRateIn($this->company, [
        'name' => 'Exempt', 'tax_type_code' => 'E', 'is_exempt' => true, 'percentage' => '0.00', 'exemption_reason' => 'Sales to the government',
    ]);
    $this->line = fn (string $quantity, string $price, array $changes = []): array => [
        'product_id' => null, 'description' => 'Network cable', 'classification_code' => '022', 'unit_code' => 'MTR',
        'quantity' => $quantity, 'unit_price' => $price, 'discount' => '0', 'tax_rate_id' => $rate->id, ...$changes,
    ];
    $this->valid = fn (): SalesDocument => validIn($this->company, ['document_uuid' => 'ORIGINAL1'], ['lines' => [($this->line)('5', '10')]]);
});

test('T-22: writes each kind of document exactly as in its reviewed file', function (string $file, Closure $document) {
    $written = currentCompany()->runFor($this->company, fn (): string => app(InvoiceDocument::class)->toJson($document->call($this), now()));

    $reviewed = (string) file_get_contents(__DIR__."/../Fixtures/lhdn/{$file}.json");
    expect(json_decode($written, true, flags: JSON_THROW_ON_ERROR))->toBe(json_decode($reviewed, true, flags: JSON_THROW_ON_ERROR));
})->with([
    'invoice' => ['invoice', fn () => issuedIn($this->company, changes: ['payment_terms' => '30 days', 'lines' => [($this->line)('3', '19.9')]])],
    'credit note' => ['credit-note', fn () => app(CreateCreditNote::class)->handle(
        ($this->valid)(), 'Damaged', [['line' => 1, 'quantity' => '2', 'goods_returned' => false]], 'key-1', User::factory()->create(),
    )],
    'debit note' => ['debit-note', fn () => app(CreateDebitNote::class)->handle(
        ($this->valid)(), 'Price was too low', [['line' => 1, 'amount' => '12.50']], 'key-1', User::factory()->create(),
    )],
    'exempt line' => ['exempt-line', fn () => issuedIn($this->company, changes: [
        'lines' => [($this->line)('1', '10'), ($this->line)('2', '30', ['tax_rate_id' => $this->exempt->id])],
    ])],
    'line discount' => ['line-discount', fn () => issuedIn($this->company, changes: ['lines' => [($this->line)('3', '19.9', ['discount' => '1.75'])]])],
]);
