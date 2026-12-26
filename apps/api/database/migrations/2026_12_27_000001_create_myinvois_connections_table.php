<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a company logs in to LHDN's MyInvois with, at most one set for each company.
     */
    public function up(): void
    {
        Schema::create('myinvois_connections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->unique()->constrained()->restrictOnDelete();
            $table->string('client_id', 100);

            // LHDN gives two, so that one still works when the other has leaked. Encrypted, so longer than they are.
            $table->text('client_secret_1');
            $table->text('client_secret_2');

            // When LHDN last accepted them.
            $table->timestamp('last_verified_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('myinvois_connections');
    }
};
