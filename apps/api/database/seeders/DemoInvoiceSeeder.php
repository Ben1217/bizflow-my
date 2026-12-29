<?php

namespace Database\Seeders;

use App\Actions\IssueInvoice;
use App\Actions\RecordPayment;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\PaymentMethod;
use App\Invoicing\DraftInvoices;
use App\Invoicing\InvoiceContent;
use App\Models\Company;
use App\Models\Customer;
use App\Models\MyInvoisConnection;
use App\Models\Product;
use App\Models\SalesDocument;
use App\Models\TaxRate;
use App\Models\User;
use App\MyInvois\ServerAddress;
use App\Tenancy\CurrentCompany;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Sample invoices in a company of their own: two drafts, and issued ones that are unpaid, partially paid and paid.
 * The issued ones are sent to the fake server, so it refuses to run when the app points to LHDN.
 * It never changes another company, so it is safe beside real work. DatabaseSeeder does not call it. Run it by name:
 * php artisan db:seed --class=DemoInvoiceSeeder
 *
 * @phpstan-import-type LineInput from InvoiceContent
 */
class DemoInvoiceSeeder extends Seeder
{
    public const COMPANY_NAME = 'Sample Company (demo data only)';

    private const KEY = 'demo-';

    private const UNPAID = 'unpaid';

    private const TIME_ZONE = 'Asia/Kuala_Lumpur';

    private const DAYS_TO_PAY = 30;

    // Clearly invented, because a TIN that looks real could belong to a real business.
    private const COMPANY = [
        'name' => self::COMPANY_NAME,
        'tin' => 'DEMO0000000',
        'registration_number' => 'DEMO-000000',
        'msic_code' => '00000',
        'address_line_1' => '1 Jalan Demo',
        'city' => 'Kuala Lumpur',
        'state' => 'Kuala Lumpur',
        'country_code' => 'MYS',
        'phone' => '+60300000000',
    ];

    // Also invented. The fake server accepts them, and LHDN would not.
    private const CONNECTION = [
        'client_id' => 'demo-fake-client',
        'client_secret_1' => 'demo-fake-secret-1',
        'client_secret_2' => 'demo-fake-secret-2',
    ];

    private const MONTHS = [
        'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December',
    ];

    // Description, unit code, unit price
    private const MONTHLY_SERVICES = [
        ['Website hosting', 'MON', '45.00'],
        ['Cloud backup', 'MON', '35.00'],
        ['Printer maintenance, with the replacement of worn parts and a report of each visit', 'MON', '180.00'],
        ['IT support by phone and email', 'HUR', '150.00'],
    ];

    public function __construct(
        private readonly DraftInvoices $draftInvoices,
        private readonly IssueInvoice $issueInvoice,
        private readonly RecordPayment $recordPayment,
    ) {}

    public function run(CurrentCompany $currentCompany): void
    {
        $this->refuseRealLhdn();

        DB::transaction(function () use ($currentCompany): void {
            // Locked, so that two runs at the same moment cannot both add the samples.
            $owner = User::query()->where('email', DevelopmentActor::EMAIL)->lockForUpdate()->first();
            if ($owner === null) {
                $this->command?->warn('No sample invoices were added. Run "make seed" first.');

                return;
            }
            if ($this->wereAdded()) {
                $this->command?->info('The sample invoices are already there. Nothing was changed.');

                return;
            }

            $company = Company::create(self::COMPANY);
            $owner->companies()->attach($company, ['role' => CompanyRole::Owner]);
            $currentCompany->runFor($company, function () use ($owner): void {
                // Only a connected company can issue.
                (new MyInvoisConnection)->forceFill([...self::CONNECTION, 'last_verified_at' => now()])->save();
                $this->addDrafts($owner);
                $this->addIssued($owner);
            });
            $this->command?->info("The sample invoices are at /companies/{$company->id}/invoices");
        });
    }

    /**
     * Its connection is invented, and no sample may ever reach LHDN, its sandbox included.
     */
    private function refuseRealLhdn(): void
    {
        foreach (ServerAddress::SETTINGS as $setting) {
            if (ServerAddress::isRealLhdn($setting)) {
                throw new LogicException(
                    'The sample invoices are only for the fake server, and MYINVOIS_'.strtoupper($setting).' is an address of LHDN.',
                );
            }
        }
    }

    /**
     * An issued invoice can never be deleted, so its key still shows it when the company was renamed.
     */
    private function wereAdded(): bool
    {
        return DB::table('sales_documents')->where('issue_key', self::KEY.self::UNPAID)->exists();
    }

    private function addDrafts(User $owner): void
    {
        $noTax = $this->taxRate('Not Applicable');

        $this->draft($owner, Customer::create(['name' => 'Contoh Trading Sdn. Bhd.']), [
            $this->line($noTax, 'A4 paper 80 gsm, 500 sheets', 'RM', '20', '14.90'),
            $this->line($noTax, 'Laser toner, black', 'H87', '2', '239.00', '28.00'),
        ], 'Please confirm the delivery address.');
        $this->draft($owner, Customer::create(['name' => 'Kedai Kopi Rekaan']), [
            $this->line($noTax, 'Coffee beans, per kilogram', 'KGM', '7.5', '68.50'),
        ]);
    }

    private function addIssued(User $owner): void
    {
        $serviceTax = $this->taxRate('Service Tax 8%');
        // The general public, because an invoice to a business needs its TIN, and an invented one could be real.
        $public = Customer::create(['name' => 'Walk-in Customer', 'is_general_public' => true]);

        $this->issue($owner, $public, self::UNPAID, [
            $this->line($serviceTax, 'Website development, per day', 'DAY', '5', '1200.00'),
            $this->line($serviceTax, 'Website hosting, per month', 'MON', '12', '45.00', '40.00'),
        ]);

        // RM 1,620.00 with tax
        $partial = $this->issue($owner, $public, 'partial', [$this->line($serviceTax, 'Office network setup', 'C62', '1', '1500.00')]);
        $this->pay($owner, $partial, 'partial', '620.00', PaymentMethod::BankTransfer, 'DEMO-TRANSFER-1');

        // RM 1,058.40 with tax
        $paid = $this->issue($owner, $public, 'paid', [$this->line($serviceTax, 'On-site technician, per day', 'DAY', '1', '980.00')]);
        $this->pay($owner, $paid, 'paid-1', '500.00', PaymentMethod::Cheque, 'DEMO-CHEQUE-1');
        $this->pay($owner, $paid, 'paid-2', '558.40', PaymentMethod::Cash, null);

        $this->issue($owner, $public, 'long', $this->yearOfServices($serviceTax));
    }

    /**
     * Enough lines for a PDF of several pages.
     *
     * @return list<LineInput>
     */
    private function yearOfServices(TaxRate $taxRate): array
    {
        $lines = [];
        foreach (self::MONTHS as $month) {
            foreach (self::MONTHLY_SERVICES as [$description, $unit, $price]) {
                $lines[] = $this->line($taxRate, "{$description}, {$month}", $unit, '1', $price);
            }
        }

        return $lines;
    }

    /**
     * @param  list<LineInput>  $lines
     */
    private function draft(User $owner, Customer $customer, array $lines, ?string $notes = null): SalesDocument
    {
        return $this->draftInvoices->create([
            'customer_id' => $customer->id,
            'due_date' => now(self::TIME_ZONE)->addDays(self::DAYS_TO_PAY)->toDateString(),
            'payment_terms' => self::DAYS_TO_PAY.' days',
            'notes' => $notes,
            'round_to_five_sen' => false,
            'lines' => $lines,
        ], $owner);
    }

    /**
     * @param  list<LineInput>  $lines
     */
    private function issue(User $owner, Customer $customer, string $key, array $lines): SalesDocument
    {
        // LHDN accepts no other classification for the general public.
        $lines = array_map(fn (array $line): array => [...$line, 'classification_code' => Product::CONSOLIDATED], $lines);
        $draft = $this->draft($owner, $customer, $lines, 'This is a sample invoice.');

        return $this->issueInvoice->handle($draft, $draft->version, self::KEY.$key, $owner);
    }

    /**
     * @param  numeric-string  $amount
     */
    private function pay(User $owner, SalesDocument $invoice, string $key, string $amount, PaymentMethod $method, ?string $reference): void
    {
        $this->recordPayment->handle($invoice, [
            'amount' => $amount,
            'paid_on' => SalesDocument::today(),
            'method' => $method->value,
            'reference' => $reference,
        ], self::KEY.$key, $owner);
    }

    /**
     * One of the rates that every new company starts with.
     */
    private function taxRate(string $name): TaxRate
    {
        return TaxRate::query()->where('name', $name)->firstOrFail();
    }

    /**
     * @param  numeric-string  $quantity
     * @param  numeric-string  $price
     * @param  numeric-string  $discount
     * @return LineInput
     */
    private function line(
        TaxRate $taxRate,
        string $description,
        string $unit,
        string $quantity,
        string $price,
        string $discount = '0.00',
    ): array {
        return [
            'product_id' => null,
            'description' => $description,
            'classification_code' => '022',
            'unit_code' => $unit,
            'quantity' => $quantity,
            'unit_price' => $price,
            'discount' => $discount,
            'tax_rate_id' => $taxRate->id,
        ];
    }
}
