<?php

use App\Actions\CreateCreditNote;
use App\Actions\CreateDebitNote;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Invoicing\InvoicePdf;
use App\Invoicing\QrCode;
use App\Jobs\FetchValidationResult;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\MyInvoisSubmission;
use App\Models\Note;
use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Smalot\PdfParser\Page;
use Smalot\PdfParser\Parser;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-26 18:00:00');
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create([...COMPANY_DETAILS, 'sst_number' => 'W10-1808-32000001', 'email' => 'jualan@contoh.test']);
    $this->otherCompany = Company::factory()->create(COMPANY_DETAILS);
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->rate = taxRateIn($this->company, ['name' => 'Service Tax 8%', 'percentage' => '8.00']);
    $this->url = "/api/companies/{$this->company->id}/invoices";

    $this->line = fn (array $changes = []): array => [
        'product_id' => null, 'description' => 'Network cable', 'classification_code' => '022', 'unit_code' => 'MTR',
        'quantity' => '3', 'unit_price' => '19.9', 'discount' => '0', 'tax_rate_id' => $this->rate->id, ...$changes,
    ];
    $this->issued = fn (array $changes = []): string => issuedIn($this->company, changes: ['lines' => [($this->line)()], ...$changes])->id;
    $this->download = fn (string $id): TestResponse => $this->get("{$this->url}/{$id}/pdf");
});

/**
 * The text of each page. Without spaces, because a PDF has no spaces where a long text continues on the next line.
 *
 * @return list<string>
 */
function pdfPages(TestResponse $response): array
{
    $pages = (new Parser)->parseContent((string) $response->assertOk()->getContent())->getPages();

    return array_map(fn (Page $page): string => withoutSpaces($page->getText()), array_values($pages));
}

function withoutSpaces(string $text): string
{
    return (string) preg_replace('/\s+/u', '', $text);
}

/**
 * Starts without any font files, as on a new server. The real ones stay as they are.
 *
 * @return string the folder that the PDF keeps its fonts in, which does not exist yet
 */
function withoutFontCache(): string
{
    $storage = sys_get_temp_dir().'/invoice-pdf-'.Str::random();
    File::makeDirectory("{$storage}/framework/cache", recursive: true);
    app()->useStoragePath($storage);
    test()->temporaryStorage = $storage;

    return "{$storage}/framework/cache/pdf-fonts";
}

afterEach(function () {
    if (isset($this->temporaryStorage)) {
        File::deleteDirectory($this->temporaryStorage);
    }
});

test('downloads the PDF of an issued invoice', function () {
    $response = ($this->download)(($this->issued)())->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename=INV-000001.pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->getContent())->toStartWith('%PDF-')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

test('shows everything that belongs on the invoice', function () {
    $exempt = taxRateIn($this->company, [
        'name' => 'Export', 'tax_type_code' => 'E', 'percentage' => '0.00', 'is_exempt' => true, 'exemption_reason' => 'Goods for export',
    ]);
    $id = ($this->issued)([
        'due_date' => '2027-01-31', 'payment_terms' => '30 days', 'notes' => "Thank you\nSee you again", 'round_to_five_sen' => true,
        'lines' => [
            ($this->line)(['discount' => '9.70']),
            ($this->line)(['description' => 'Export goods', 'unit_code' => 'KGM', 'quantity' => '2.5', 'unit_price' => '1000.1234', 'tax_rate_id' => $exempt->id]),
        ],
    ]);

    $pages = pdfPages(($this->download)($id));

    expect($pages)->toHaveCount(1);
    foreach ([
        'INV-000001', '27 Dec 2026', '31 Jan 2027', '30 days', 'Page 1 of 1',
        // Seller and buyer
        'Syarikat Contoh Sdn. Bhd.', 'C2584563222', '202001234567', 'W10-1808-32000001', 'Lot 66', '50480 Kuala Lumpur', 'jualan@contoh.test',
        'Kedai Maju', 'C2584563200', '12 Jalan Besar', '+60123456789',
        // Lines
        'Network cable', '3 MTR', '19.90', '9.70', '50.00', 'Service Tax 8%', '4.00', '54.00',
        'Export goods', '2.5 KGM', '1,000.1234', '2,500.31', 'Goods for export',
        // Totals, with 2,554.31 rounded to five sen
        'Service Tax', 'Tax exemption', '2,550.31', '2,554.31', '-0.01', 'RM 2,554.30',
        'Thank you', 'See you again',
    ] as $text) {
        expect($pages[0])->toContain(withoutSpaces($text));
    }
    // The ID number of the buyer stays private, and payments are not a part of the invoice.
    expect($pages[0])->not->toContain('201901234567')->not->toContain('Paid')->not->toContain('null');
});

test('leaves out what the invoice does not have', function () {
    $page = pdfPages(($this->download)(($this->issued)()))[0];

    expect($page)->not->toContain('Duedate')->not->toContain('Paymentterms')->not->toContain('Notes')->not->toContain('Rounding');
});

test('stays the same when the company, customer, product, tax rate or payments change later', function () {
    $product = productIn($this->company, ['sku' => 'CBL-001', 'name' => 'Cable']);
    $id = ($this->issued)(['lines' => [($this->line)(['product_id' => $product->id])]]);
    $before = pdfPages(($this->download)($id));

    currentCompany()->runFor($this->company, function () use ($product, $id): void {
        $this->company->update(['name' => 'New company', 'tin' => 'C1', 'address_line_1' => 'Moved']);
        $this->company->newQuery()->getConnection()->table('customers')->update(['name' => 'New customer', 'tin' => 'C2']);
        $product->update(['sku' => 'NEW', 'name' => 'New product', 'unit_price' => '1']);
        $this->rate->update(['name' => 'New rate', 'percentage' => '10.00']);
        $this->postJson("{$this->url}/{$id}/payments", [
            'amount' => '1', 'paid_on' => '2026-12-27', 'method' => '01', 'reference' => null,
        ], ['Idempotency-Key' => 'a'])->assertOk();
    });

    expect(pdfPages(($this->download)($id)))->toBe($before);
});

test('long descriptions wrap and stay complete', function (string $description) {
    $id = ($this->issued)(['lines' => array_fill(0, 3, ($this->line)(['description' => $description]))]);

    $text = implode('', pdfPages(($this->download)($id)));

    expect(mb_substr_count($text, withoutSpaces($description)))->toBe(3);
})->with([
    'words' => [fn (): string => mb_substr(str_repeat('Supply and installation of network cabling ', 8), 0, 299).'.'],
    'one long word' => [fn (): string => str_repeat('Abcdefghij', 30)],
    // The font for Chinese needs a space of its own, or this cannot be printed.
    'Chinese between words' => [fn (): string => str_repeat('陈 word ', 40)],
    'Chinese' => [fn (): string => str_repeat('陈记贸易有限公司發貨單', 27)],
]);

test('the longest possible invoice fits in the memory', function () {
    // Every change between the two fonts takes memory, so this is the worst that can be saved.
    $mixed = str_repeat('陈a', 150);

    $pages = pdfPages(($this->download)(($this->issued)(['lines' => array_fill(0, 100, ($this->line)(['description' => $mixed]))])));

    expect(mb_substr_count(implode('', $pages), $mixed))->toBe(100);
});

test('Chinese names are printed', function () {
    $this->company->update(['name' => '陈记贸易有限公司 Sdn. Bhd.']);

    expect(pdfPages(($this->download)(($this->issued)()))[0])->toContain('陈记贸易有限公司Sdn.Bhd.');
});

test('the first PDF works when another request creates the font folder at the same moment', function () {
    $id = ($this->issued)(['notes' => '谢谢']);
    $fonts = withoutFontCache();
    File::swap(new class($fonts) extends Filesystem
    {
        public function __construct(private readonly string $fonts) {}

        // Answers that the folder is missing, and then the other request creates it.
        public function isDirectory($directory): bool
        {
            $exists = parent::isDirectory($directory);
            if (! $exists && $directory === $this->fonts) {
                mkdir($directory);
            }

            return $exists;
        }
    });

    expect(pdfPages(($this->download)($id))[0])->toContain('谢谢');
});

test('waits while another request adds the font', function () {
    $id = ($this->issued)(['notes' => '谢谢']);
    $fonts = withoutFontCache();
    File::makeDirectory($fonts);
    // Has to be another process. It keeps the lock for three seconds, or until it sees that nobody waits for it.
    $other = Process::start([PHP_BINARY, '-r', <<<'PHP'
        $lock = fopen("{$argv[1]}/lock", 'c');
        flock($lock, LOCK_EX);
        echo 'locked,';
        $end = microtime(true) + 3;
        do {
            usleep(10_000);
            $isIgnored = glob("{$argv[1]}/noto*") !== [];
        } while (! $isIgnored && microtime(true) < $end);
        echo $isIgnored ? 'ignored' : 'respected';
        PHP, $fonts]);
    $other->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'locked'));

    $pages = pdfPages(($this->download)($id));

    expect($other->wait()->output())->toBe('locked,respected')
        ->and($pages[0])->toContain('谢谢');
});

test('a long invoice repeats the headings, shows every line once, and ends with the totals', function () {
    $lines = array_map(fn (int $number): array => ($this->line)(['description' => sprintf('Item-%03d-end', $number)]), range(1, 100));

    $pages = pdfPages(($this->download)(($this->issued)(['lines' => $lines])));

    $count = count($pages);
    expect($count)->toBeGreaterThan(2);
    foreach ($pages as $index => $page) {
        expect($page)->toContain('Page'.($index + 1)."of{$count}")->toContain('INV-000001')
            // A heading with no line below it would be useless, and so would lines without one.
            ->and(str_contains($page, 'Beforetax(RM)Tax(RM)'))->toBe(str_contains($page, 'Item-'));
    }
    preg_match_all('/Item-(\d{3})-end/', implode('', $pages), $found);
    expect($found[1])->toBe(array_map(fn (int $number): string => sprintf('%03d', $number), range(1, 100)))
        ->and(Str::substrCount(implode('', $pages), 'Totalpayable'))->toBe(1)
        ->and($pages[$count - 1])->toContain('Totalpayable')->toContain('RM6,448.00');
});

test('the totals are never split over two pages', function (int $count) {
    $lines = array_fill(0, $count, ($this->line)());

    $pages = pdfPages(($this->download)(($this->issued)(['lines' => $lines, 'round_to_five_sen' => true])));

    $withTotals = array_filter($pages, fn (string $page): bool => str_contains($page, 'Totalpayable'));
    expect($withTotals)->toHaveCount(1)
        ->and(reset($withTotals))->toContain('Taxbytype')->toContain('Totalexcludingtax')->toContain('Rounding');
    // Some of these lengths end just where the totals no longer fit.
})->with(range(14, 26, 2));

test('the largest amounts and a full page of notes are printed completely', function () {
    $notes = implode("\n", array_map(fn (int $number): string => "Note {$number}.", range(1, 180)));
    $id = ($this->issued)([
        'notes' => $notes,
        'lines' => [($this->line)(['quantity' => '99999999999.9999', 'unit_price' => '90', 'tax_rate_id' => $this->rate->id])],
    ]);

    $text = implode('', pdfPages(($this->download)($id)));

    expect($text)->toContain('99,999,999,999.9999')->toContain('8,999,999,999,999.99')->toContain('RM9,719,999,999,999.99')
        ->toContain('Note1.')->toContain('Note180.');
});

test('T-29: text of the user is printed and never read as HTML', function () {
    $evil = '<script type="text/php">echo 1;</script><b>bold</b> <img src="http://example.test/x.png"> &amp; {{ 7*7 }}';
    $id = ($this->issued)(['notes' => $evil, 'payment_terms' => $evil, 'lines' => [($this->line)(['description' => $evil])]]);

    expect(mb_substr_count(implode('', pdfPages(($this->download)($id))), withoutSpaces($evil)))->toBe(3);
});

/**
 * Where each QR code is drawn: the page, and its width in millimetres with the white border.
 *
 * @return list<array{page: int, width: float}>
 */
function qrCodesIn(TestResponse $response): array
{
    $found = [];
    foreach (array_values((new Parser)->parseContent((string) $response->getContent())->getPages()) as $index => $page) {
        // The scale of the image, and then its own size, turned upside down. Nothing else on the invoice is an image.
        preg_match_all('/([\d.]+) 0\.000 0\.000 \1 [\d.]+ [\d.]+ cm\s+1\.000 0\.000 0\.000 -1\.000 0\.000 ([\d.]+) cm/', $page->get('Contents')->getContent(), $matches, PREG_SET_ORDER);
        foreach ($matches as [, $scale, $size]) {
            $found[] = ['page' => $index + 1, 'width' => (float) $scale * (float) $size * 25.4 / 72];
        }
    }

    return $found;
}

test('a valid invoice shows the QR code, the ID and the time of LHDN in Malaysian time', function () {
    $response = ($this->download)(validIn($this->company)->id);

    expect(pdfPages($response)[0])
        ->toContain('LHDNdocumentIDDOCUMENT1')
        // 17:30 in UTC, so already the next day.
        ->toContain('ValidatedbyLHDN27Dec2026,1:30am')
        ->and(qrCodesIn($response))->toHaveCount(1)
        // So that the code itself stays over 32 mm without its white border.
        ->and(qrCodesIn($response)[0]['width'])->toBeGreaterThan(39.5)->toBeLessThan(40.5);
});

test('the same invoice gets the QR code when LHDN finds it valid', function () {
    $invoice = validIn($this->company);
    $setStatus = fn (string $status) => currentCompany()->runFor($this->company, fn () => $invoice->forceFill(['status' => $status])->save());

    foreach (['queued', 'needs_reconciliation', 'submitted', 'invalid', 'rejected'] as $status) {
        $setStatus($status);
        $response = ($this->download)($invoice->id);
        expect(pdfPages($response)[0])->not->toContain('LHDNdocumentID')->and(qrCodesIn($response))->toBe([]);
    }

    $setStatus('valid');
    expect(qrCodesIn(($this->download)($invoice->id)))->toHaveCount(1);
});

test('T-18: an invoice sent on 31 December in UTC shows that and 1 January in Malaysian time', function () {
    $this->travelTo('2026-12-31 16:30:00');
    $id = ($this->issued)();
    expect(implode('', pdfPages(($this->download)($id))))->not->toContain('SenttoLHDN');
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    Queue::fake([FetchValidationResult::class]);
    Http::preventStrayRequests();
    Http::fake([
        '*/connect/token' => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]),
        '*/documentsubmissions/' => Http::response([
            'submissionUid' => 'SUBMISSION1', 'rejectedDocuments' => [],
            'acceptedDocuments' => [['uuid' => 'DOCUMENT1', 'invoiceCodeNumber' => 'INV-000001']],
        ], 202),
    ]);

    app()->call([new SubmitInvoice($this->company->id, $id), 'handle']);

    [$request] = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/documentsubmissions/'))->sole();
    $document = json_decode((string) base64_decode($request->data()['documents'][0]['document']), true)['Invoice'][0];
    expect($document)->toMatchArray(['IssueDate' => [['_' => '2026-12-31']], 'IssueTime' => [['_' => '16:30:00Z']]])
        ->and(pdfPages(($this->download)($id))[0])
        ->toContain('Issuedate1Jan2027')
        ->toContain('SenttoLHDN31Dec2026,4:30pmUTC(1Jan2027,12:30amMalaysiantime)');
});

test('the PDF shows the time in the document that LHDN has, and not of a later attempt', function (string $status) {
    $invoice = validIn($this->company, ['issued_at' => '2026-12-26 17:00:00', 'sent_at' => '2026-12-26 18:00:00']);
    currentCompany()->runFor($this->company, fn () => $invoice->forceFill(['status' => $status])->save());

    expect(pdfPages(($this->download)($invoice->id))[0])
        ->toContain('SenttoLHDN26Dec2026,5:00pmUTC(27Dec2026,1:00amMalaysiantime)');
})->with(['submitted', 'valid', 'invalid']);

test('a cancelled invoice says so, with the time in Malaysian time, and has no QR code', function () {
    $invoice = validIn($this->company);
    expect(pdfPages(($this->download)($invoice->id))[0])->not->toContain('CANCELLED');
    currentCompany()->runFor($this->company, fn () => $invoice->forceFill([
        'status' => 'cancelled', 'cancelled_at' => '2026-12-27 17:30:00', 'cancel_reason' => 'Secret of Ali',
    ])->save());

    $response = ($this->download)($invoice->id);

    expect(pdfPages($response)[0])
        ->toContain('CANCELLED')
        ->toContain('Cancelledon28Dec2026,1:30am')
        ->not->toContain('LHDN')
        ->not->toContain('SecretofAli')
        ->and(qrCodesIn($response))->toBe([]);
});

test('the PDF uses the result that LHDN gave after the invoice was read', function () {
    $pdf = currentCompany()->runFor($this->company, function (): string {
        // As it was read before LHDN answered.
        $invoice = validIn($this->company)->setRelation('submissions', new Collection)->forceFill(['status' => 'submitted'])->syncOriginal();

        return app(InvoicePdf::class)->render($invoice);
    });

    expect((new Parser)->parseContent($pdf)->getText())->toContain('LHDN document ID');
});

test('a valid invoice prints without what LHDN left out', function () {
    $response = ($this->download)(validIn($this->company, ['long_id' => null, 'validated_at' => null])->id);

    expect(pdfPages($response)[0])->toContain('LHDNdocumentIDDOCUMENT1')->not->toContain('ValidatedbyLHDN')
        ->and(qrCodesIn($response))->toBe([]);
});

test('a long valid invoice has one QR code, on the first page, and whole totals', function (int $count) {
    $invoice = validIn($this->company, ['long_id' => str_repeat('L', 255)], ['lines' => array_fill(0, $count, ($this->line)()), 'round_to_five_sen' => true]);

    $response = ($this->download)($invoice->id);

    $withTotals = array_filter(pdfPages($response), fn (string $page): bool => str_contains($page, 'Totalpayable'));
    expect(array_column(qrCodesIn($response), 'page'))->toBe([1])
        ->and($withTotals)->toHaveCount(1)
        ->and(reset($withTotals))->toContain('Taxbytype')->toContain('Totalexcludingtax')->toContain('Rounding');
})->with([...range(12, 26, 2), 100]);

test('a draft has no PDF', function () {
    ($this->download)(draftIn($this->company)->id)
        ->assertConflict()
        ->assertJson(['message' => 'A draft has no PDF. Issue the invoice first.']);
});

test('T-24: the PDF of another company cannot be downloaded', function () {
    $foreign = issuedIn($this->otherCompany)->id;

    ($this->download)($foreign)->assertNotFound();
    $this->get("/api/companies/{$this->otherCompany->id}/invoices/{$foreign}/pdf")->assertNotFound();
});

test('the PDF leaves out the ID number of a seller who is a person', function () {
    $this->company->update(['registration_type' => 'NRIC', 'registration_number' => '900101015555']);

    expect(implode('', pdfPages(($this->download)(($this->issued)()))))
        ->toContain('C2584563222')
        ->not->toContain('900101015555', 'Registrationnumber');
});

/*
 * Credit and debit notes
 */

dataset('both kinds of note', [
    'credit note' => ['credit-note', 'CN-000001', 'Total credited'],
    'debit note' => ['debit-note', 'DN-000001', 'Total debited'],
]);

/**
 * @param  list<array<string, mixed>>  $lines
 */
function noteOf(string $kind, SalesDocument $invoice, array $lines, string $reason = 'Agreed with Ali'): Note
{
    $action = ['credit-note' => CreateCreditNote::class, 'debit-note' => CreateDebitNote::class][$kind];

    return currentCompany()->runFor(test()->company, fn (): Note => whileConnected(
        fn (): Note => app($action)->handle($invoice, $reason, $lines, (string) Str::uuid(), User::factory()->create()),
    ));
}

function downloadNote(Note $note): TestResponse
{
    return test()->get('/api/companies/'.test()->company->id."/{$note->type->folder()}/{$note->id}/pdf");
}

/**
 * What LHDN answered about the note, which has another ID there than its invoice.
 *
 * @param  array<string, mixed>  $changes
 */
function letLhdnAccept(Note $note, array $changes = []): void
{
    currentCompany()->runFor(test()->company, function () use ($note, $changes): void {
        (new MyInvoisSubmission)->forceFill([
            'sales_document_id' => $note->id, 'status' => 'accepted', 'issued_at' => '2026-12-26 17:00:00', 'answered_at' => now(),
            'document_uuid' => 'NOTE1', 'long_id' => 'LONG2', 'validated_at' => '2026-12-26 17:30:00',
        ])->save();
        $note->forceFill(['status' => 'valid', ...$changes])->save();
    });
}

test('downloads the PDF of a note, with the number of its invoice and the reason', function (string $kind, string $number, string $total) {
    $invoice = validIn($this->company, changes: ['lines' => [($this->line)(), ($this->line)(['description' => 'Installation'])], 'notes' => 'Only on the invoice']);

    $response = downloadNote(noteOf($kind, $invoice, [['line' => 2, 'amount' => '10.00']], "Agreed with Ali\nOn the phone"))
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', "attachment; filename={$number}.pdf")
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $name = ucfirst(str_replace('-', ' ', $kind));
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    $pages = pdfPages($response);
    expect($pages)->toHaveCount(1);
    foreach ([
        "{$name} number {$number}", 'For invoice INV-000001', 'Issue date 27 Dec 2026', "{$name} {$number}", 'Page 1 of 1',
        'Syarikat Contoh Sdn. Bhd.', 'C2584563222', 'Kedai Maju', 'C2584563200',
        'Reason', 'Agreed with Ali', 'On the phone',
        // The second line of the invoice, for RM 10.00 with 8% tax.
        '2 Installation', 'Service Tax 8%', 'Total excluding tax RM 10.00', 'Tax RM 0.80', "{$total} RM 10.80",
    ] as $text) {
        expect($pages[0])->toContain(withoutSpaces($text));
    }
    expect($pages[0])->not->toContain('Invoicenumber')->not->toContain('Totalpayable')->not->toContain('Networkcable')
        ->not->toContain('Onlyontheinvoice')->not->toContain('201901234567');
})->with('both kinds of note');

test('the PDF of a credit note says how much of each line is credited', function () {
    $invoice = validIn($this->company, changes: ['lines' => [($this->line)(), ($this->line)(['description' => 'Installation'])]]);

    $page = pdfPages(downloadNote(noteOf('credit-note', $invoice, [
        ['line' => 1, 'quantity' => '2', 'goods_returned' => true], ['line' => 2, 'amount' => '5.00'],
    ])))[0];

    // 2 of RM 19.90 with 8% tax, and RM 5.00 with 8% tax.
    expect($page)->toContain('Credited')
        ->toMatch('/1NetworkcableServiceTax8%2MTR39\.803\.1842\.98/')
        ->toMatch('/2InstallationServiceTax8%Amountonly5\.000\.405\.40/')
        ->toContain('RM48.38');
});

test('the PDF of a debit note has no column for a quantity', function () {
    $note = noteOf('debit-note', validIn($this->company), [['line' => 1, 'amount' => '5.00']]);

    expect(pdfPages(downloadNote($note))[0])->not->toContain('Credited')->not->toContain('Quantity')->not->toContain('Amountonly');
});

test('a note gets its own QR code and LHDN ID, and never those of its invoice', function (string $kind) {
    $note = noteOf($kind, validIn($this->company), [['line' => 1, 'amount' => '10.00']]);
    $before = downloadNote($note);
    expect(pdfPages($before)[0])->not->toContain('LHDNdocumentID')->and(qrCodesIn($before))->toBe([]);

    config(['myinvois.portal_url' => 'https://portal.test']);
    $printed = [];
    View::composer('pdf.invoice', function (Illuminate\View\View $view) use (&$printed): void {
        $printed[] = $view->getData()['qrCode'];
    });
    letLhdnAccept($note);
    $response = downloadNote($note);

    expect($printed)->toBe([QrCode::image('https://portal.test/NOTE1/share/LONG2')])
        ->and(pdfPages($response)[0])->toContain('LHDNdocumentIDNOTE1')->not->toContain('DOCUMENT1')
        ->toContain('SenttoLHDN26Dec2026,5:00pmUTC(27Dec2026,1:00amMalaysiantime)')
        ->toContain('ValidatedbyLHDN27Dec2026,1:30am')
        ->and(qrCodesIn($response))->toHaveCount(1);
})->with('both kinds of note');

test('a cancelled note says so and has no QR code', function (string $kind) {
    $note = noteOf($kind, validIn($this->company), [['line' => 1, 'amount' => '10.00']]);
    letLhdnAccept($note, ['status' => 'cancelled', 'cancelled_at' => '2026-12-27 17:30:00', 'cancel_reason' => 'Secret of Ali']);

    $response = downloadNote($note);

    expect(pdfPages($response)[0])->toContain('CANCELLED')->toContain('Cancelledon28Dec2026,1:30am')->not->toContain('SecretofAli')
        ->and(qrCodesIn($response))->toBe([]);
})->with('both kinds of note');

test('the PDF of a note stays the same when the invoice is cancelled or the company changes later', function (string $kind) {
    $invoice = validIn($this->company);
    $note = noteOf($kind, $invoice, [['line' => 1, 'amount' => '10.00']]);
    $before = pdfPages(downloadNote($note));

    $this->company->update(['name' => 'New company', 'tin' => 'C1']);
    currentCompany()->runFor($this->company, fn () => $invoice->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save());

    expect(pdfPages(downloadNote($note)))->toBe($before);
})->with('both kinds of note');

test('a long note repeats the headings, shows every line once, and ends with the totals', function (string $kind, string $number, string $total) {
    $lines = array_map(fn (int $line): array => ($this->line)(['description' => sprintf('Item-%03d-end', $line)]), range(1, 100));
    $note = noteOf($kind, validIn($this->company, changes: ['lines' => $lines]), array_map(fn (int $line): array => ['line' => $line, 'amount' => '1.00'], range(1, 100)));

    $pages = pdfPages(downloadNote($note));

    $count = count($pages);
    expect($count)->toBeGreaterThan(1);
    foreach ($pages as $index => $page) {
        expect($page)->toContain('Page'.($index + 1)."of{$count}")->toContain($number)
            ->and(str_contains($page, 'InvoicelineDescription'))->toBe(str_contains($page, 'Item-'));
    }
    preg_match_all('/Item-(\d{3})-end/', implode('', $pages), $found);
    expect($found[1])->toBe(array_map(fn (int $line): string => sprintf('%03d', $line), range(1, 100)))
        ->and($pages[$count - 1])->toContain(withoutSpaces("{$total} RM 108.00"));
})->with('both kinds of note');

test('T-29: the reason of a note is printed completely and never read as HTML', function (string $kind) {
    $evil = '<script type="text/php">echo 1;</script><b>bold</b> <img src="http://example.test/x.png"> &amp; {{ 7*7 }} 谢谢';
    $reason = mb_str_pad($evil, 300, 'Abcdefghij');

    expect(pdfPages(downloadNote(noteOf($kind, validIn($this->company), [['line' => 1, 'amount' => '1.00']], $reason)))[0])
        ->toContain(withoutSpaces($reason));
})->with('both kinds of note');

test('T-24: a user from another company cannot download the PDF of a note', function (string $kind) {
    $note = noteOf($kind, validIn($this->company), [['line' => 1, 'amount' => '10.00']]);
    $path = "{$note->type->folder()}/{$note->id}/pdf";
    $outsider = User::factory()->create();
    $outsider->companies()->attach($this->otherCompany, ['role' => CompanyRole::Owner]);
    // The note has a PDF, so a 404 below is not about a missing one.
    downloadNote($note)->assertOk();

    $this->actingAs($outsider);

    $this->get("/api/companies/{$this->otherCompany->id}")->assertOk();
    foreach ([$this->company, $this->otherCompany] as $company) {
        $response = $this->get("/api/companies/{$company->id}/{$path}")->assertNotFound();
        expect($response->getContent())->not->toContain('%PDF');
    }
})->with('both kinds of note');

test('T-24: the PDF of a note is only found in its own company and under its own kind', function (string $kind) {
    $note = noteOf($kind, validIn($this->company), [['line' => 1, 'amount' => '10.00']]);
    $folder = $kind === 'credit-note' ? 'debit-notes' : 'credit-notes';

    $this->get("/api/companies/{$this->otherCompany->id}/{$note->type->folder()}/{$note->id}/pdf")->assertNotFound();
    $this->get("/api/companies/{$this->company->id}/{$folder}/{$note->id}/pdf")->assertNotFound();
    $this->get("{$this->url}/{$note->id}/pdf")->assertNotFound();
})->with('both kinds of note');
