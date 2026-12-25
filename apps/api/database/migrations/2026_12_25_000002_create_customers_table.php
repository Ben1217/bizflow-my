<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lengths follow the buyer fields LHDN publishes for e-Invoice v1.1:
     * https://sdk.myinvois.hasil.gov.my/documents/invoice-v1-1/ (read 2026-12-25)
     */
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->restrictOnDelete();
            $table->string('name', 300);

            // The TIN is not unique, because LHDN gives one TIN to all buyers of the general public.
            $table->string('tin', 14)->nullable();
            $table->string('tin_status', 20)->default('not_checked');
            $table->string('id_type', 10)->nullable();

            // Encrypted. The longest ID has 20 characters, which take 228 characters once encrypted,
            // or 340 when each of them needs four bytes. The rest is room for a longer cipher output.
            $table->string('id_value', 512)->nullable();
            $table->string('sst_number', 35)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('email', 320)->nullable();
            $table->string('address_line_1', 150)->nullable();
            $table->string('address_line_2', 150)->nullable();
            $table->string('address_line_3', 150)->nullable();
            $table->string('postcode', 50)->nullable();
            $table->string('city', 50)->nullable();
            $table->string('state', 50)->nullable();
            $table->char('country_code', 3)->nullable();
            $table->boolean('is_general_public')->default(false);
            $table->timestamps();

            $table->index(['company_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
