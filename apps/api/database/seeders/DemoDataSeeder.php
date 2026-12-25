<?php

namespace Database\Seeders;

use App\Actions\ChangeStock;
use App\Auth\DevelopmentActor;
use App\Enums\StockReason;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\TaxRate;
use App\Tenancy\CurrentCompany;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Fictitious customers and products for the demo company that DatabaseSeeder creates.
 * It only fills an empty list and products without stock history, so running it again never changes or repeats records.
 */
class DemoDataSeeder extends Seeder
{
    private const SERVICE_TAX = ['name' => 'Service Tax 8%', 'tax_type_code' => '02', 'percentage' => '8.00', 'is_exempt' => false];

    private const NO_TAX = ['name' => 'Not Applicable', 'tax_type_code' => '06', 'percentage' => '0.00', 'is_exempt' => false];

    // No TIN or ID, because an invented one could belong to a real business.
    private const CUSTOMERS = [
        ['name' => 'Walk-in Customer', 'is_general_public' => true],
        ['name' => 'Contoh Trading Sdn. Bhd.', 'email' => 'accounts@contoh-trading.test', 'address_line_1' => '1 Jalan Contoh', 'postcode' => '50000', 'city' => 'Kuala Lumpur', 'state' => 'Kuala Lumpur', 'country_code' => 'MYS'],
        ['name' => 'Kedai Kopi Rekaan', 'email' => 'hello@kopi-rekaan.test', 'address_line_1' => '2 Lorong Rekaan', 'postcode' => '10000', 'city' => 'George Town', 'state' => 'Pulau Pinang', 'country_code' => 'MYS'],
        ['name' => 'Sample Engineering Sdn. Bhd.', 'email' => 'finance@sample-engineering.test', 'address_line_1' => '3 Persiaran Sampel', 'postcode' => '80000', 'city' => 'Johor Bahru', 'state' => 'Johor', 'country_code' => 'MYS'],
        ['name' => 'Example Design Studio', 'email' => 'studio@example-design.test', 'address_line_1' => '4 Jalan Misalan', 'postcode' => '93000', 'city' => 'Kuching', 'state' => 'Sarawak', 'country_code' => 'MYS'],
    ];

    // Enough that no demo product starts at its reorder level.
    private const OPENING_BALANCE_IN_REORDER_LEVELS = 3;

    // SKU, name, unit code, unit price, classification code, reorder level. Kept in stock, no tax.
    private const GOODS = [
        ['PPR-A4-80', 'A4 paper 80 gsm, 500 sheets', 'RM', '14.9000', '022', '40.0000'],
        ['PPR-A3-80', 'A3 paper 80 gsm, 500 sheets', 'RM', '29.8000', '022', '10.0000'],
        ['PEN-BLU', 'Ballpoint pen, blue', 'H87', '1.2000', '022', '100.0000'],
        ['PEN-BLK', 'Ballpoint pen, black', 'H87', '1.2000', '022', '100.0000'],
        ['PEN-BOX50', 'Ballpoint pens, box of 50', 'XBX', '52.5000', '022', '5.0000'],
        ['MRK-WB4', 'Whiteboard markers, set of 4', 'SET', '12.9000', '022', '20.0000'],
        ['NTB-A5', 'Notebook A5, ruled', 'H87', '6.5000', '022', '50.0000'],
        ['FLD-LVR', 'Lever arch file', 'H87', '7.9000', '022', '30.0000'],
        ['STP-STD', 'Stapler, standard', 'H87', '15.9000', '022', '10.0000'],
        ['STP-REF', 'Staples, box of 5000', 'XBX', '4.3500', '022', '30.0000'],
        ['ENV-DL', 'Envelopes DL, pack of 100', 'XPK', '13.5000', '022', '15.0000'],
        ['LBL-SHP', 'Shipping label', 'H87', '0.0875', '022', '2000.0000'],
        ['TNR-BLK', 'Laser toner, black', 'H87', '239.0000', '022', '4.0000'],
        ['CBL-CAT6', 'Network cable Cat 6, per metre', 'MTR', '2.3500', '022', '200.0000'],
        ['CBL-HDMI', 'HDMI cable 2 m', 'H87', '24.9000', '022', '15.0000'],
        ['MSE-WRL', 'Wireless mouse', 'H87', '49.9000', '022', '10.0000'],
        ['KBD-USB', 'USB keyboard', 'H87', '59.9000', '022', '10.0000'],
        ['MON-24', 'Monitor 24 inch', 'H87', '549.0000', '022', '3.0000'],
        ['LAP-14', 'Laptop 14 inch', 'H87', '3299.0000', '003', '2.0000'],
        ['TAB-10', 'Tablet 10 inch', 'H87', '1199.0000', '003', '2.0000'],
        ['CHR-OFF', 'Office chair', 'H87', '389.0000', '022', '3.0000'],
        ['COF-BEAN', 'Coffee beans, per kilogram', 'KGM', '68.5000', '022', '2.5000'],
    ];

    // SKU, name, unit code, unit price, classification code. Never in stock, with service tax.
    private const SERVICES = [
        ['SVC-ITSUP', 'IT support, per hour', 'HUR', '150.0000', '022'],
        ['SVC-ONSITE', 'On-site technician, per day', 'DAY', '980.0000', '022'],
        ['SVC-NETSET', 'Office network setup', 'C62', '1500.0000', '022'],
        ['SVC-REPAIR', 'Computer repair', 'C62', '120.0000', '030'],
        ['SVC-MAINT', 'Printer maintenance, per month', 'MON', '180.0000', '030'],
        ['SVC-WEBDEV', 'Website development, per day', 'DAY', '1200.0000', '022'],
        ['SVC-HOST', 'Website hosting, per month', 'MON', '45.0000', '022'],
        ['SVC-BACKUP', 'Cloud backup, per month', 'MON', '35.0000', '022'],
    ];

    public function run(CurrentCompany $currentCompany, ChangeStock $changeStock): void
    {
        $company = DevelopmentActor::resolve()?->companies()->first();

        if ($company instanceof Company) {
            $currentCompany->runFor($company, fn () => DB::transaction(function () use ($changeStock): void {
                $this->addCustomers();
                $this->addProducts();
                $this->addOpeningBalances($changeStock);
            }));
        }
    }

    private function addCustomers(): void
    {
        if (Customer::query()->exists()) {
            return;
        }

        foreach (self::CUSTOMERS as $customer) {
            Customer::create($customer);
        }
    }

    private function addProducts(): void
    {
        if (Product::query()->exists()) {
            return;
        }

        // Found again by name and value, or added when the company deleted or changed its copy.
        $noTax = TaxRate::firstOrCreate(self::NO_TAX);
        $serviceTax = TaxRate::firstOrCreate(self::SERVICE_TAX);

        foreach (self::GOODS as [$sku, $name, $unit, $price, $classification, $reorderLevel]) {
            $this->addProduct($noTax, $sku, $name, $unit, $price, $classification, $reorderLevel);
        }
        foreach (self::SERVICES as [$sku, $name, $unit, $price, $classification]) {
            $this->addProduct($serviceTax, $sku, $name, $unit, $price, $classification);
        }
    }

    private function addOpeningBalances(ChangeStock $changeStock): void
    {
        $products = Product::query()
            ->whereIn('sku', array_column(self::GOODS, 0))
            ->where('track_stock', true)
            ->doesntHave('stockLevel')
            ->get()
            ->keyBy('sku');

        foreach (self::GOODS as [$sku, , , , , $reorderLevel]) {
            if ($products->has($sku)) {
                $quantity = bcmul($reorderLevel, (string) self::OPENING_BALANCE_IN_REORDER_LEVELS, 4);
                $changeStock->handle($products[$sku], StockReason::OpeningBalance, $quantity, note: null, user: null);
            }
        }
    }

    private function addProduct(
        TaxRate $taxRate,
        string $sku,
        string $name,
        string $unit,
        string $price,
        string $classification,
        ?string $reorderLevel = null,
    ): void {
        Product::create([
            'sku' => $sku,
            'name' => $name,
            'unit_code' => $unit,
            'unit_price' => $price,
            'default_tax_rate_id' => $taxRate->id,
            'classification_code' => $classification,
            'track_stock' => $reorderLevel !== null,
            'reorder_level' => $reorderLevel,
        ]);
    }
}
