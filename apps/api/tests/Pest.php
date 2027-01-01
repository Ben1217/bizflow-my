<?php

use App\Actions\CreateCreditNote;
use App\Actions\CreateDebitNote;
use App\Actions\IssueInvoice;
use App\Enums\CompanyRole;
use App\Invoicing\DraftInvoices;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\DebitNote;
use App\Models\MyInvoisConnection;
use App\Models\MyInvoisSubmission;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use App\Models\TaxRate;
use App\Models\User;
use App\Tenancy\BelongsToCompany;
use App\Tenancy\CurrentCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Finder\SplFileInfo;
use Tests\Support\ScopedRecord;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

const MONEY_VECTORS = __DIR__.'/../../../fixtures/money-vectors.json';

// Everything an invoice needs before it can be issued.
const COMPANY_DETAILS = [
    'name' => 'Syarikat Contoh Sdn. Bhd.',
    'tin' => 'C2584563222',
    'registration_type' => 'BRN',
    'registration_number' => '202001234567',
    'sst_number' => null,
    'msic_code' => '46510',
    'address_line_1' => 'Lot 66',
    'address_line_2' => null,
    'address_line_3' => null,
    'postcode' => '50480',
    'city' => 'Kuala Lumpur',
    'state' => '14',
    'country_code' => 'MYS',
    'phone' => '+60312345678',
    'email' => null,
];

const CUSTOMER_DETAILS = [
    'name' => 'Kedai Maju',
    'tin' => 'C2584563200',
    'id_type' => 'BRN',
    'id_value' => '201901234567',
    'sst_number' => null,
    'phone' => '+60123456789',
    'email' => null,
    'address_line_1' => '12 Jalan Besar',
    'address_line_2' => null,
    'address_line_3' => null,
    'postcode' => null,
    'city' => 'Ipoh',
    'state' => '08',
    'country_code' => 'MYS',
    'is_general_public' => false,
];

/**
 * The frontend reads the same file, see apps/web/tests/invoice-amounts.test.ts.
 *
 * @return array<string, array{array<string, mixed>}>
 */
function moneyVectors(): array
{
    $vectors = json_decode((string) file_get_contents(MONEY_VECTORS), true, flags: JSON_THROW_ON_ERROR);

    return array_combine(array_column($vectors, 'name'), array_map(fn (array $vector): array => [$vector], $vectors));
}

/**
 * @return array<string, array{method: string, uri: string}>
 */
function apiRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RegisteredRoute $route): bool => Str::startsWith($route->uri(), 'api/'))
        ->flatMap(fn (RegisteredRoute $route): array => collect($route->methods())
            ->reject(fn (string $method): bool => $method === 'HEAD')
            ->mapWithKeys(fn (string $method): array => [
                "{$method} {$route->uri()}" => ['method' => $method, 'uri' => $route->uri()],
            ])
            ->all())
        ->all();
}

/**
 * Sends requests as the app in a browser does. Each call is a fresh request, so only the cookie can keep the user logged in.
 */
function asBrowser(?string $session = null): TestCase
{
    // Saved in the database as in the real app. The session object would otherwise keep the user from the request before.
    config(['session.driver' => 'database']);
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    Auth::forgetGuards();
    $test = test()->withHeader('Referer', config('app.url').'/');

    return $test->withCredentials()->withCookie(config('session.cookie'), $session ?? 'none');
}

function logIn(string $email, string $password, ?string $session = null): TestResponse
{
    return asBrowser($session)->postJson('/api/auth/login', ['email' => $email, 'password' => $password]);
}

function sessionOf(TestResponse $response): string
{
    return (string) $response->getCookie(config('session.cookie'))?->getValue();
}

function currentCompany(): CurrentCompany
{
    return app(CurrentCompany::class);
}

function recordIn(Company $company): ScopedRecord
{
    $user = User::factory()->create();
    $user->companies()->attach($company, ['role' => CompanyRole::Owner]);

    return ScopedRecord::withoutGlobalScopes()->where('user_id', $user->id)->firstOrFail();
}

/**
 * @param  array<string, mixed>  $attributes
 */
function taxRateIn(Company $company, array $attributes = []): TaxRate
{
    return currentCompany()->runFor($company, fn (): TaxRate => TaxRate::factory()->create($attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function customerIn(Company $company, array $attributes = []): Customer
{
    return currentCompany()->runFor($company, fn (): Customer => Customer::factory()->create($attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function productIn(Company $company, array $attributes = []): Product
{
    return currentCompany()->runFor($company, fn (): Product => Product::factory()->create($attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function draftIn(Company $company, array $attributes = []): SalesDocument
{
    return currentCompany()->runFor($company, fn (): SalesDocument => SalesDocument::factory()->create($attributes));
}

/**
 * Issued through the real action, with one line that has no tax and no product. The company needs COMPANY_DETAILS.
 * Only a connected company can issue. One that is not gets a connection for just that moment, and nothing is sent.
 *
 * @param  array<string, mixed>  $changes  to the input of the draft
 */
function issuedIn(Company $company, string $price = '100', array $changes = []): SalesDocument
{
    $customer = customerIn($company, CUSTOMER_DETAILS);
    $rate = taxRateIn($company, ['name' => 'No tax', 'tax_type_code' => '06', 'percentage' => '0.00']);
    $user = User::factory()->create();

    return currentCompany()->runFor($company, function () use ($customer, $rate, $user, $price, $changes): SalesDocument {
        $draft = app(DraftInvoices::class)->create([
            'customer_id' => $customer->id, 'due_date' => null, 'payment_terms' => null, 'notes' => null,
            'round_to_five_sen' => false,
            'lines' => [[
                'product_id' => null, 'description' => 'Consulting', 'classification_code' => '022', 'unit_code' => 'HUR',
                'quantity' => '1', 'unit_price' => $price, 'discount' => '0', 'tax_rate_id' => $rate->id,
            ]],
            ...$changes,
        ], $user);

        $issue = fn (): SalesDocument => app(IssueInvoice::class)->handle($draft, $draft->version, "issue-{$draft->id}", $user);

        return whileConnected($issue);
    });
}

/**
 * Issues something for the current company, which gets a connection for just that moment when it has none. Then nothing is sent.
 *
 * @template TDocument of SalesDocument
 *
 * @param  Closure(): TDocument  $issue
 * @return TDocument
 */
function whileConnected(Closure $issue): SalesDocument
{
    if (MyInvoisConnection::query()->exists()) {
        return $issue();
    }

    $connection = MyInvoisConnection::factory()->create();
    try {
        return Queue::fakeFor($issue, [SubmitInvoice::class]);
    } finally {
        $connection->delete();
    }
}

/**
 * LHDN refuses a note that waits to be sent, so from then on only this app decides whether it can be cancelled.
 */
function letLhdnRefuse(string $noteId): void
{
    DB::table('sales_documents')->where('id', $noteId)->where('status', 'queued')->update(['status' => 'rejected']);
}

/**
 * An issued invoice that LHDN found valid.
 *
 * @param  array<string, mixed>  $submission
 * @param  array<string, mixed>  $changes
 */
function validIn(Company $company, array $submission = [], array $changes = []): SalesDocument
{
    $invoice = issuedIn($company, changes: $changes);

    return currentCompany()->runFor($company, function () use ($invoice, $submission): SalesDocument {
        (new MyInvoisSubmission)->forceFill([
            'sales_document_id' => $invoice->id, 'status' => 'accepted', 'issued_at' => now(), 'answered_at' => now(),
            'document_uuid' => 'DOCUMENT1', 'long_id' => 'LONG1', 'validated_at' => '2026-12-26 17:30:00', ...$submission,
        ])->save();
        $invoice->forceFill(['status' => 'valid'])->save();

        return $invoice;
    });
}

/**
 * An issued invoice that LHDN found invalid.
 *
 * @param  array<string, mixed>  $changes  to the input of the draft
 */
function invalidIn(Company $company, array $changes = []): SalesDocument
{
    $invoice = validIn($company, [
        'document_uuid' => (string) Str::ulid(), 'errors' => [['code' => 'CV317', 'message' => 'Wrong state']],
    ], $changes);

    return currentCompany()->runFor($company, function () use ($invoice): SalesDocument {
        $invoice->forceFill(['status' => 'invalid'])->save();

        return $invoice->fresh();
    });
}

/**
 * What the page sends to correct an invoice, when the user changed nothing.
 *
 * @param  array<string, mixed>  $changes
 * @param  array<string, mixed>  $firstLine  changes to its first line
 * @return array<string, mixed>
 */
function correctionOf(SalesDocument $invoice, array $changes = [], array $firstLine = []): array
{
    return currentCompany()->runFor(Company::query()->findOrFail($invoice->company_id), function () use ($invoice, $changes, $firstLine): array {
        $invoice = $invoice->fresh('lines');
        $lines = $invoice->lines->map(fn (SalesDocumentLine $line): array => [
            ...$line->only(['product_id', 'description', 'classification_code', 'unit_code', 'quantity', 'unit_price', 'discount']),
            'tax_rate_id' => null, 'saved_line' => $line->position, 'keeps_saved_tax' => true,
        ])->all();
        $lines[0] = [...$lines[0], ...$firstLine];

        return [
            'version' => $invoice->version, 'customer_id' => $invoice->customer_id, 'customer_details' => 'saved', 'company_details' => 'saved',
            'due_date' => $invoice->due_date?->toDateString(), 'payment_terms' => $invoice->payment_terms, 'notes' => $invoice->notes,
            'round_to_five_sen' => $invoice->round_to_five_sen, 'lines' => $lines, ...$changes,
        ];
    });
}

/**
 * @param  array<string, mixed>  $attributes
 */
function paymentOf(SalesDocument $invoice, array $attributes = []): Payment
{
    return currentCompany()->runFor(
        Company::query()->findOrFail($invoice->company_id),
        fn (): Payment => Payment::factory()->create(['sales_document_id' => $invoice->id, ...$attributes]),
    );
}

/**
 * Issues a real credit note for RM 1.00 of the first line of a valid invoice.
 */
function creditNoteOf(SalesDocument $invoice): CreditNote
{
    return currentCompany()->runFor(Company::query()->findOrFail($invoice->company_id), fn (): CreditNote => whileConnected(fn (): CreditNote => app(CreateCreditNote::class)
        ->handle($invoice, 'Damaged', [['line' => 1, 'amount' => '1.00']], (string) Str::uuid(), User::factory()->create())));
}

/**
 * Issues a real debit note for RM 1.00 on the first line of a valid invoice.
 */
function debitNoteOf(SalesDocument $invoice): DebitNote
{
    return currentCompany()->runFor(Company::query()->findOrFail($invoice->company_id), fn (): DebitNote => whileConnected(fn (): DebitNote => app(CreateDebitNote::class)
        ->handle($invoice, 'Price was too low', [['line' => 1, 'amount' => '1.00']], (string) Str::uuid(), User::factory()->create())));
}

/**
 * How many of the simultaneous requests got each status.
 *
 * @param  list<array{status: int}>  $answers
 * @return array<int, int>
 */
function statuses(array $answers): array
{
    return collect($answers)->countBy('status')->sortKeys()->all();
}

/**
 * @return list<class-string>
 */
function modelsIn(string $directory, string $namespace): array
{
    return collect(File::allFiles($directory))
        ->map(fn (SplFileInfo $file): string => $namespace.'\\'
            .str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname()))
        ->filter(fn (string $class): bool => is_subclass_of($class, Model::class)
            && ! (new ReflectionClass($class))->isAbstract())
        ->values()
        ->all();
}

/**
 * @return list<class-string>
 */
function unscopedCompanyModels(string $directory, string $namespace): array
{
    return collect(modelsIn($directory, $namespace))
        ->filter(fn (string $class): bool => Schema::hasColumn((new $class)->getTable(), 'company_id'))
        ->reject(fn (string $class): bool => in_array(BelongsToCompany::class, class_uses_recursive($class), true))
        ->values()
        ->all();
}
