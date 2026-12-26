<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Money received for an issued invoice. What is paid and what is left are always added up from these rows.
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('sales_document_id');
            $table->decimal('amount', 15, 2);
            $table->date('paid_on');
            $table->string('method', 2);
            $table->string('reference', 100)->nullable();

            // The Idempotency-Key of the request, so that a repeated request does not record the payment again.
            $table->string('payment_key', 100);
            $table->foreignUlid('created_by')->constrained('users')->restrictOnDelete();

            // A payment that was a mistake is voided and never deleted, so that the history stays complete.
            $table->timestamp('voided_at')->nullable();
            $table->foreignUlid('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'payment_key']);

            // Includes the company, so the database itself refuses an invoice of another company.
            $table->foreign(['company_id', 'sales_document_id'])
                ->references(['company_id', 'id'])->on('sales_documents')
                ->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE payments
            ADD CONSTRAINT payments_amount_check CHECK (amount > 0),
            ADD CONSTRAINT payments_voided_check CHECK ((voided_at IS NULL) = (voided_by IS NULL))
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
