<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lengths follow the line fields LHDN publishes for e-Invoice v1.1:
     * https://sdk.myinvois.hasil.gov.my/documents/invoice-v1-1/ (read 2026-12-25)
     */
    public function up(): void
    {
        Schema::create('sales_document_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('sales_document_id');
            $table->unsignedSmallInteger('position');

            // Empty for a line that is not in the product list.
            $table->foreignUlid('product_id')->nullable();
            $table->string('description', 300)->nullable();
            $table->string('classification_code', 3)->nullable();
            $table->string('unit_code', 3)->nullable();
            $table->decimal('quantity', 15, 4);
            $table->decimal('unit_price', 15, 4);
            $table->decimal('discount', 15, 2);

            // Copied from the tax rate, so that a later change of the rate does not change the invoice.
            $table->foreignUlid('tax_rate_id')->nullable();
            $table->string('tax_name', 100)->nullable();
            $table->string('tax_type_code', 2)->nullable();
            $table->decimal('tax_percentage', 5, 2)->nullable();
            $table->string('tax_exemption_reason', 300)->nullable();
            $table->decimal('gross', 15, 2);
            $table->decimal('taxable', 15, 2);
            $table->decimal('tax', 15, 2);
            $table->decimal('total', 15, 2);
            $table->timestamps();

            // Named, because MySQL refuses the longer name that Laravel would choose.
            $table->unique(['company_id', 'sales_document_id', 'position'], 'sales_document_lines_position_unique');

            // These include the company, so the database itself refuses records of another company.
            $table->foreign(['company_id', 'sales_document_id'])
                ->references(['company_id', 'id'])->on('sales_documents')
                ->cascadeOnDelete();
            $table->foreign(['company_id', 'product_id'])
                ->references(['company_id', 'id'])->on('products')
                ->restrictOnDelete();
            $table->foreign(['company_id', 'tax_rate_id'])
                ->references(['company_id', 'id'])->on('tax_rates')
                ->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE sales_document_lines
            ADD CONSTRAINT sales_document_lines_quantity_check CHECK (quantity > 0),
            ADD CONSTRAINT sales_document_lines_unit_price_check CHECK (unit_price >= 0),
            ADD CONSTRAINT sales_document_lines_discount_check CHECK (discount >= 0 AND discount <= gross),
            ADD CONSTRAINT sales_document_lines_tax_copy_check CHECK ((tax_rate_id IS NULL) = (tax_type_code IS NULL))
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_document_lines');
    }
};
