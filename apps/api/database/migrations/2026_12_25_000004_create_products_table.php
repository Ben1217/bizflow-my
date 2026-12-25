<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The name, description and code lengths follow the invoice line fields LHDN publishes for e-Invoice v1.1:
     * https://sdk.myinvois.hasil.gov.my/documents/invoice-v1-1/ (read 2026-12-25)
     */
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->restrictOnDelete();
            $table->string('sku', 50);
            $table->string('name', 300);
            $table->string('description', 300)->nullable();
            $table->string('unit_code', 3);
            $table->decimal('unit_price', 15, 4);
            $table->foreignUlid('default_tax_rate_id');
            $table->char('classification_code', 3);
            $table->boolean('track_stock')->default(false);

            // Has decimals, because some units are measured, such as kilograms and metres.
            $table->decimal('reorder_level', 15, 4)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'sku']);
            $table->index(['company_id', 'name']);
            $table->index(['company_id', 'default_tax_rate_id']);

            // Includes the company, so the database itself refuses a tax rate of another company.
            $table->foreign(['company_id', 'default_tax_rate_id'])
                ->references(['company_id', 'id'])->on('tax_rates')
                ->restrictOnDelete();
        });

        // Also stops bulk updates and scripts, which skip the form validation.
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_unit_price_check CHECK (unit_price >= 0)');
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_reorder_level_check CHECK (reorder_level >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
