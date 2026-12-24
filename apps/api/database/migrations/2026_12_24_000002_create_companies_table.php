<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lengths follow the supplier and address fields LHDN publishes for e-Invoice v1.1:
     * https://sdk.myinvois.hasil.gov.my/documents/invoice-v1-1/ (read 2026-12-24)
     */
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 300);

            // Optional, so a company can exist before its profile is filled in.
            // The TIN is not unique, so a clash cannot reveal that another company exists.
            $table->string('tin', 14)->nullable()->index();
            $table->string('registration_number', 20)->nullable();
            $table->string('sst_number', 35)->nullable();
            $table->char('msic_code', 5)->nullable();
            $table->string('address_line_1', 150)->nullable();
            $table->string('address_line_2', 150)->nullable();
            $table->string('address_line_3', 150)->nullable();
            $table->string('postcode', 50)->nullable();
            $table->string('city', 50)->nullable();
            $table->string('state', 50)->nullable();
            $table->char('country_code', 3)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('email', 320)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('companies');
    }
};
