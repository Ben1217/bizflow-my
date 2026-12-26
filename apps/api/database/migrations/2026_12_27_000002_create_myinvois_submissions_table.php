<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each attempt to get an invoice to LHDN. The document itself is not kept, because it holds customer details and
     * can be written again from the invoice and the moment of issue.
     */
    public function up(): void
    {
        Schema::create('myinvois_submissions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('sales_document_id');
            $table->string('status', 20);

            // The moment of issue in the document. LHDN recognises a second copy only when it is the same.
            $table->timestamp('issued_at');
            $table->char('document_hash', 64)->nullable();

            // Set just before the document is sent. While there is no answer, LHDN may or may not have it.
            $table->timestamp('sent_at')->nullable();

            // Until then one worker is busy with it, and no other may touch it.
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('retry_at')->nullable();
            $table->string('problem', 20)->nullable();

            // LHDN's own IDs, of the request and of the document.
            $table->string('submission_uid', 100)->nullable();
            $table->string('document_uuid', 100)->nullable()->unique();
            $table->timestamp('answered_at')->nullable();

            // Why LHDN rejected it. Encrypted, because the messages can repeat customer details.
            $table->text('errors')->nullable();
            $table->timestamps();

            // Includes the company, so the database itself refuses an invoice of another company.
            $table->foreign(['company_id', 'sales_document_id'])
                ->references(['company_id', 'id'])->on('sales_documents')
                ->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE myinvois_submissions ADD CONSTRAINT myinvois_submissions_accepted_check
            CHECK ((status = 'accepted') = (document_uuid IS NOT NULL))
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('myinvois_submissions');
    }
};
