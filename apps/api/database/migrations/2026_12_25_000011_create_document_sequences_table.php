<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The number that the next issued document gets, for each company and type.
     */
    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->restrictOnDelete();
            $table->string('document_type', 20);
            $table->unsignedBigInteger('next_number')->default(1);
            $table->timestamps();

            $table->unique(['company_id', 'document_type']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_next_number_check CHECK (next_number >= 1)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('document_sequences');
    }
};
