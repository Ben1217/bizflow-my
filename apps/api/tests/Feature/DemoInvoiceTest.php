<?php

use App\Auth\DevelopmentActor;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoInvoiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Smalot\PdfParser\Parser;

uses(RefreshDatabase::class);

const SEEDED_TABLES = [
    'users', 'companies', 'company_members', 'tax_rates', 'customers', 'products', 'sales_documents', 'sales_document_lines',
    'payments', 'document_sequences', 'stock_movements', 'stock_levels', 'audit_logs', 'myinvois_connections',
];

/**
 * Every row, by table and ID.
 *
 * @return array<string, array<string, mixed>>
 */
function seededRows(): array
{
    return collect(SEEDED_TABLES)
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->keyBy('id')->all()])
        ->all();
}

function sampleCompany(): Company
{
    return Company::query()->where('name', DemoInvoiceSeeder::COMPANY_NAME)->sole();
}

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    // The samples are queued for the fake server, which the tests do not have.
    Queue::fake([SubmitInvoice::class]);
    $this->seed(DatabaseSeeder::class);
    $this->url = fn (): string => '/api/companies/'.sampleCompany()->id.'/invoices';
});

test('seeds drafts and an unpaid, a partially paid and a fully paid invoice in a company of their own', function () {
    $this->seed(DemoInvoiceSeeder::class);

    $rows = new Collection($this->getJson(($this->url)())->assertOk()->json('data'));
    expect($rows->countBy('status')->sortKeys()->all())->toBe(['draft' => 2, 'queued' => 4])
        ->and($rows->pluck('payment_status')->filter()->countBy()->sortKeys()->all())->toBe(['paid' => 1, 'partial' => 1, 'unpaid' => 2])
        ->and($rows->pluck('number')->filter()->sort()->values()->all())->toBe(['INV-000001', 'INV-000002', 'INV-000003', 'INV-000004']);
});

test('changes no row that was there before, and adds rows only to its own company', function () {
    $company = User::where('email', DevelopmentActor::EMAIL)->firstOrFail()->companies()->sole();
    issuedIn(tap($company)->update(COMPANY_DETAILS));
    $before = seededRows();

    $this->seed(DemoInvoiceSeeder::class);

    $sample = sampleCompany();
    foreach (seededRows() as $table => $rows) {
        expect(array_intersect_key($rows, $before[$table]))->toEqual($before[$table]);

        foreach (array_diff_key($rows, $before[$table]) as $added) {
            expect($table === 'companies' ? $added->id : $added->company_id)->toBe($sample->id);
        }
    }
    expect($sample->id)->not->toBe($company->id);
});

test('refuses to run when the app points to a real address of LHDN, and writes nothing', function (string $setting, string $address) {
    config(["myinvois.{$setting}" => $address, 'myinvois.allow_production' => true]);
    $before = seededRows();

    expect(fn () => $this->seed(DemoInvoiceSeeder::class))
        ->toThrow(LogicException::class, 'The sample invoices are only for the fake server, and MYINVOIS_'.strtoupper($setting).' is an address of LHDN.');

    expect(seededRows())->toEqual($before);
    Queue::assertNothingPushed();
})->with(['identity_url', 'api_url', 'portal_url'])->with([
    'sandbox' => 'https://preprod-api.myinvois.hasil.gov.my', 'production' => 'https://API.myinvois.hasil.gov.my/',
]);

test('the samples are queued with an invented connection, which belongs only to their company', function () {
    $this->seed(DemoInvoiceSeeder::class);

    Queue::assertPushedTimes(SubmitInvoice::class, 4);
    Queue::assertPushed(SubmitInvoice::class, fn (SubmitInvoice $job): bool => $job->companyId === sampleCompany()->id);
    expect(DB::table('myinvois_connections')->sole())->toMatchObject(['company_id' => sampleCompany()->id, 'client_id' => 'demo-fake-client']);
    $connection = currentCompany()->runFor(sampleCompany(), fn () => MyInvoisConnection::query()->sole());
    expect($connection->client_secret_1)->toStartWith('demo-');
});

test('the samples have no stock or products', function () {
    $this->seed(DemoInvoiceSeeder::class);

    foreach (['products', 'stock_movements', 'stock_levels'] as $table) {
        expect(DB::table($table)->where('company_id', sampleCompany()->id)->exists())->toBeFalse();
    }
});

test('the existing company stays the first one of the owner', function () {
    $first = User::where('email', DevelopmentActor::EMAIL)->firstOrFail()->companies()->sole();

    $this->seed(DemoInvoiceSeeder::class);

    $companies = $this->getJson('/api/auth/me')->assertOk()->json('data.companies');
    expect(array_column($companies, 'id'))->toBe([$first->id, sampleCompany()->id]);
});

test('one sample is long enough for a PDF of several pages', function () {
    $this->seed(DemoInvoiceSeeder::class);
    $id = DB::table('sales_documents')->where('issue_key', 'demo-long')->value('id');

    $pdf = $this->get(($this->url)()."/{$id}/pdf")->assertOk()->getContent();

    expect((new Parser)->parseContent((string) $pdf)->getPages())->not->toHaveCount(1);
});

test('seeding again changes nothing, also after the samples were changed', function () {
    $this->seed(DemoInvoiceSeeder::class);
    $unpaid = DB::table('sales_documents')->where('issue_key', 'demo-unpaid')->value('id');
    $this->postJson(($this->url)()."/{$unpaid}/payments", [
        'amount' => '1', 'paid_on' => SalesDocument::today(), 'method' => '01', 'reference' => null,
    ], ['Idempotency-Key' => 'own'])->assertOk();
    sampleCompany()->update(['name' => 'Renamed']);
    $before = seededRows();

    $this->travel(2)->days();
    $this->seed(DemoInvoiceSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(seededRows())->toEqual($before);
});

test('the normal seeding does not add the samples', function () {
    expect(DB::table('sales_documents')->count())->toBe(0)
        ->and(Company::query()->count())->toBe(1);
});

test('adds nothing without the owner that the normal seeding creates', function () {
    User::where('email', DevelopmentActor::EMAIL)->update(['email' => 'someone-else@bizflow.test']);
    $before = seededRows();

    $this->seed(DemoInvoiceSeeder::class);

    expect(seededRows())->toEqual($before);
});
