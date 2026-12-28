<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LHDN wants the kind of number too, because a person without a business uses an IC or a passport:
     * https://sdk.myinvois.hasil.gov.my/documents/invoice-v1-0/ (read 2026-12-28)
     *
     * Until now every number was sent as a BRN, so the companies that exist keep that.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('registration_type', 10)->default('BRN')->after('tin');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('registration_type');
        });
    }
};
