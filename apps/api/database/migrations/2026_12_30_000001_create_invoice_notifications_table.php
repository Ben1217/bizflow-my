<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The emails that tell a user that an invoice needs them. The address is not kept here, only whose it is.
     */
    public function up(): void
    {
        Schema::create('invoice_notifications', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('sales_document_id');
            $table->foreignUlid('user_id')->index()->constrained()->restrictOnDelete();

            // The action that started the attempt: the invoice was issued, corrected or sent again by hand.
            $table->foreignUlid('audit_log_id')->constrained()->restrictOnDelete();
            $table->string('result', 30);

            // When it was last given to the queue. Empty while the queue could not be reached.
            $table->timestamp('queued_at')->nullable();

            // Until then one worker is busy with it, and no other may send it.
            $table->timestamp('claimed_until')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('created_at');

            // One email for each attempt and result, even when two workers find out at once.
            $table->unique(['audit_log_id', 'result']);
            // Finds the ones that were missed.
            $table->index(['sent_at', 'created_at']);

            // Includes the company, so the database itself refuses an invoice of another company.
            $table->foreign(['company_id', 'sales_document_id'])
                ->references(['company_id', 'id'])->on('sales_documents')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_notifications');
    }
};
