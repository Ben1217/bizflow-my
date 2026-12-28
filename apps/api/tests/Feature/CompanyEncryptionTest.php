<?php

use App\Actions\EncryptCompanyDetails;
use App\Models\Company;
use App\Models\SalesDocument;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;

uses(RefreshDatabase::class);

const DETAILS_OF_A_PERSON = [...COMPANY_DETAILS, 'tin' => 'IG12345678901', 'registration_type' => 'NRIC', 'registration_number' => '900101015555'];

beforeEach(function () {
    $this->company = Company::factory()->create(DETAILS_OF_A_PERSON);
    $this->invoice = issuedIn($this->company);
    $this->draft = draftIn($this->company);
    $this->empty = Company::factory()->create(['tin' => null, 'registration_number' => null]);
    $this->row = fn (): object => DB::table('companies')->find($this->company->id);
    $this->snapshot = fn (): ?string => DB::table('sales_documents')->where('id', $this->invoice->id)->value('company_snapshot');
    // As the rows were before anything was encrypted, with the spaces that MySQL writes into JSON.
    $this->makePlain = function (): void {
        DB::table('companies')->where('id', $this->company->id)->update([
            'tin' => 'IG12345678901', 'registration_number' => '900101015555', 'updated_at' => '2026-01-01 00:00:00',
        ]);
        DB::table('sales_documents')->where('id', $this->invoice->id)->update([
            'company_snapshot' => '{"tin": "IG12345678901", "name": "Ünïcode 店 / \"A\"", "registration_number": "900101015555"}',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    };
    $this->rows = fn (): array => [
        DB::table('companies')->orderBy('id')->get()->all(), DB::table('sales_documents')->orderBy('id')->get()->all(),
    ];
    $this->run = function (array $options = []): array {
        $exit = Artisan::call('company-details:encrypt', ['--database' => DB::connection()->getDatabaseName(), ...$options]);

        return [$exit, Artisan::output()];
    };
});

test('the TIN, the registration number and the saved company details are encrypted in the database', function () {
    foreach ([($this->row)()->tin, ($this->row)()->registration_number, ($this->snapshot)()] as $raw) {
        expect(Encrypter::appearsEncrypted($raw))->toBeTrue()
            ->and($raw)->not->toContain('IG12345678901')->not->toContain('900101015555');
    }

    $company = $this->company->fresh();
    $invoice = currentCompany()->runFor($this->company, fn () => SalesDocument::query()->findOrFail($this->invoice->id));
    expect($company->tin)->toBe('IG12345678901')->and($company->registration_number)->toBe('900101015555')
        ->and($invoice->company_snapshot)->toMatchArray(['tin' => 'IG12345678901', 'registration_number' => '900101015555']);
});

test('empty details stay empty', function () {
    $row = DB::table('companies')->find($this->empty->id);

    expect([$row->tin, $row->registration_number])->toBe([null, null])
        ->and(DB::table('sales_documents')->where('id', $this->draft->id)->value('company_snapshot'))->toBeNull();
});

test('the longest details fit into their columns', function () {
    $this->company->update(['tin' => str_repeat('C', 14), 'registration_number' => str_repeat('😀', 20)]);

    expect($this->company->fresh()->registration_number)->toBe(str_repeat('😀', 20));
});

test('old rows are encrypted, and only those three columns change', function () {
    ($this->makePlain)();
    [$companies, $invoices] = ($this->rows)();
    $snapshot = ($this->snapshot)();

    [$exit, $output] = ($this->run)();

    expect($exit)->toBe(0)
        ->and($output)->toContain('companies.tin: 1 encrypted, 0 already done, 1 empty')
        ->toContain('sales_documents.company_snapshot: 1 encrypted, 0 already done, 1 empty')
        ->and(Crypt::decryptString(($this->row)()->tin))->toBe('IG12345678901')
        ->and(Crypt::decryptString(($this->row)()->registration_number))->toBe('900101015555')
        ->and(Crypt::decryptString(($this->snapshot)()))->toBe($snapshot);
    $without = fn (array $rows, string ...$columns): array => array_map(fn (object $row): array => Arr::except((array) $row, $columns), $rows);
    [$companiesAfter, $invoicesAfter] = ($this->rows)();
    expect($without($companiesAfter, 'tin', 'registration_number'))->toBe($without($companies, 'tin', 'registration_number'))
        ->and($without($invoicesAfter, 'company_snapshot'))->toBe($without($invoices, 'company_snapshot'));
});

test('running it twice changes nothing the second time', function () {
    ($this->makePlain)();
    ($this->run)();
    $rows = ($this->rows)();

    [$exit, $output] = ($this->run)();

    expect($exit)->toBe(0)->and(($this->rows)())->toEqual($rows)
        ->and($output)->toContain('companies.tin: 0 encrypted, 1 already done, 1 empty');
});

test('undo brings back exactly the same rows', function () {
    ($this->makePlain)();
    $rows = ($this->rows)();
    ($this->run)();
    expect(($this->rows)())->not->toEqual($rows);

    [$exit, $output] = ($this->run)(['--undo' => true]);

    expect($exit)->toBe(0)->and(($this->rows)())->toEqual($rows)
        ->and($output)->toContain('companies.registration_number: 1 decrypted, 0 already done, 1 empty');
});

test('verify counts what is encrypted, plain and empty, and changes nothing', function () {
    ($this->makePlain)();
    DB::table('companies')->where('id', $this->company->id)->update(['tin' => Crypt::encryptString('IG12345678901')]);
    $rows = ($this->rows)();

    [$exit, $output] = ($this->run)(['--verify' => true]);

    expect($exit)->toBe(0)->and(($this->rows)())->toEqual($rows)
        ->and($output)->toContain('companies.tin: 1 encrypted and readable, 0 plain, 1 empty')
        ->toContain('companies.registration_number: 0 encrypted and readable, 1 plain, 1 empty');
});

test('a value of another key stops everything, and nothing is changed', function (array $options) {
    ($this->makePlain)();
    $options === ['--undo' => true] && ($this->run)();
    $foreign = (new Encrypter(random_bytes(32), 'aes-256-cbc'))->encryptString('secret of another key');
    // Its row comes last, after the others were written.
    DB::table('sales_documents')->where('id', $this->draft->id)->update(['company_snapshot' => $foreign]);
    $rows = ($this->rows)();

    [$exit, $output] = ($this->run)($options);

    expect($exit)->toBe(1)->and(($this->rows)())->toEqual($rows)
        ->and($output)->toContain("DecryptException at sales_documents {$this->draft->id} company_snapshot")
        ->toContain('Nothing was changed.');
})->with(['encrypt' => [[]], 'undo' => [['--undo' => true]], 'verify' => [['--verify' => true]]]);

test('nothing is changed when a row reads differently after it was written', function () {
    ($this->makePlain)();
    $rows = ($this->rows)();
    $envelope = Crypt::encryptString('something else');
    Crypt::shouldReceive('encryptString')->andReturn($envelope);
    Crypt::shouldReceive('decryptString')->andReturn('something else');

    [$exit, $output] = ($this->run)();

    expect($exit)->toBe(1)->and(($this->rows)())->toEqual($rows)->and($output)->toContain('UnexpectedValueException at companies');
});

test('no value is ever printed or logged, also when a query fails', function (array $options, bool $fails) {
    ($this->makePlain)();
    $options === ['--undo' => true] && ($this->run)();
    $rows = ($this->rows)();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message;
    });
    Exceptions::fake();
    $seen = '';
    DB::beforeExecuting(function (string $query, array $bindings) use ($fails, &$seen): void {
        if ($fails && str_starts_with($query, 'update')) {
            // Laravel's own message has the values in it.
            $exception = new QueryException('mysql', $query, $bindings, new PDOException('SQLSTATE[HY000]: Broken'));
            $seen = $exception->getMessage();
            throw $exception;
        }
    });

    [$exit, $output] = ($this->run)($options);

    expect($exit)->toBe($fails ? 1 : 0)->and($logged)->toBe([]);
    Exceptions::assertNothingReported();
    foreach (['IG12345678901', '900101015555', 'Ünïcode', 'eyJpdiI6'] as $private) {
        expect($output)->not->toContain($private);
    }
    if ($fails) {
        expect($output)->toContain('QueryException at companies')->and(($this->rows)())->toEqual($rows)
            ->and($seen)->toContain($options === [] ? 'eyJpdiI6' : 'IG12345678901');
    }
})->with([
    'encrypt' => [[], false], 'undo' => [['--undo' => true], false], 'verify' => [['--verify' => true], false],
    'encrypt with a failing query' => [[], true], 'undo with a failing query' => [['--undo' => true], true],
]);

test('stops before anything else when the database is not the one that was named', function (array $options) {
    ($this->makePlain)();
    $rows = ($this->rows)();

    [$exit, $output] = ($this->run)($options);

    expect($exit)->toBe(1)->and(($this->rows)())->toEqual($rows)->and($output)->toContain('Stopped:')->not->toContain('companies.tin');
})->with([
    'another name' => [['--database' => 'invoicedesk_practice']],
    'another name to undo' => [['--database' => 'invoicedesk_practice', '--undo' => true]],
    'another name to verify' => [['--database' => 'invoicedesk_practice', '--verify' => true]],
    'other capitals' => [['--database' => 'INVOICEDESK_TEST']],
    'no name' => [['--database' => null]],
    'two things at once' => [['--undo' => true, '--verify' => true]],
    'compared with itself' => [['--verify' => true, '--against' => 'invoicedesk_test']],
    'compared with something that is no name' => [['--verify' => true, '--against' => 'other`.x; drop']],
    'compared without verifying' => [['--against' => 'invoicedesk_original']],
]);

test('comparing with a database that is not there fails without details', function () {
    [$exit, $output] = ($this->run)(['--verify' => true, '--against' => 'invoicedesk_missing']);

    expect($exit)->toBe(1)->and($output)->toContain('QueryException')->not->toContain('select');
});

test('finds every value that is different, missing or new, and never says what it is', function () {
    expect(EncryptCompanyDetails::differences(
        ['a' => 'same', 'b' => 'old', 'c' => null, 'd' => 'only here', 'e' => null, 'g' => null],
        ['a' => 'same', 'b' => 'new', 'c' => '', 'e' => null, 'f' => 'only there', 'h' => null],
    ))->toBe(['b', 'c', 'd', 'f', 'g', 'h']);
});
