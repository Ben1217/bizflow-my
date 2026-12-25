<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An invoice, as a draft or issued. Lengths follow the fields LHDN publishes for e-Invoice v1.1:
     * https://sdk.myinvois.hasil.gov.my/documents/invoice-v1-1/ (read 2026-12-25)
     */
    public function up(): void
    {
        Schema::create('sales_documents', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->string('status', 20);

            // Empty until the document is issued, so that a deleted draft leaves no gap.
            $table->string('number', 50)->nullable();
            $table->foreignUlid('customer_id')->nullable();
            $table->date('issue_date')->nullable();
            $table->date('due_date')->nullable();
            $table->string('payment_terms', 300)->nullable();
            $table->string('notes', 2000)->nullable();
            $table->boolean('round_to_five_sen')->default(false);
            $table->decimal('total_excluding_tax', 15, 2);
            $table->decimal('total_tax', 15, 2);
            $table->decimal('total_including_tax', 15, 2);
            $table->decimal('rounding', 15, 2);
            $table->decimal('total_payable', 15, 2);

            // Goes up on every save, so that a save from an outdated screen can be refused.
            $table->unsignedInteger('version');
            $table->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->unique(['company_id', 'id']);

            // Includes the company, so the database itself refuses a customer of another company.
            $table->foreign(['company_id', 'customer_id'])
                ->references(['company_id', 'id'])->on('customers')
                ->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE sales_documents ADD CONSTRAINT sales_documents_number_check
            CHECK ((status = 'draft') = (number IS NULL))
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_documents');
    }
};
