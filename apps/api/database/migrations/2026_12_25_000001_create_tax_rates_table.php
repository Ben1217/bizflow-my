<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The code and reason lengths follow the tax fields LHDN publishes for e-Invoice v1.1:
     * https://sdk.myinvois.hasil.gov.my/documents/invoice-v1-1/ (read 2026-12-25)
     */
    public function up(): void
    {
        Schema::create('tax_rates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('tax_type_code', 2);
            $table->decimal('percentage', 5, 2);
            $table->boolean('is_exempt')->default(false);
            $table->string('exemption_reason', 300)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'name']);
        });

        // Also stops bulk updates and scripts, which skip the form validation.
        DB::statement(<<<'SQL'
            ALTER TABLE tax_rates ADD CONSTRAINT tax_rates_exemption_reason_check
            CHECK (is_exempt = 0 OR (exemption_reason IS NOT NULL AND TRIM(exemption_reason) <> ''))
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_rates');
    }
};
