<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What an invoice said before each correction. Rows are only ever added.
     */
    public function up(): void
    {
        Schema::create('sales_document_corrections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('sales_document_id');
            $table->foreignUlid('user_id')->index()->constrained()->restrictOnDelete();

            // The version that was replaced.
            $table->unsignedInteger('version');

            // The Idempotency-Key of the request, so that a repeated request does not correct again.
            $table->string('correction_key', 100);

            // Encrypted, because notes and descriptions can hold personal details too. 100 long lines do not fit in TEXT.
            $table->mediumText('content');
            $table->timestamp('created_at');

            $table->unique(['company_id', 'correction_key']);
            // Named, because MySQL refuses the longer name that Laravel would choose.
            $table->unique(['company_id', 'sales_document_id', 'version'], 'sales_document_corrections_version_unique');

            // Includes the company, so the database itself refuses an invoice of another company.
            $table->foreign(['company_id', 'sales_document_id'])
                ->references(['company_id', 'id'])->on('sales_documents')
                ->restrictOnDelete();
        });

        // Finds everything that an invoice took and gave back, by its number.
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->index(['company_id', 'note']);
        });
    }

    public function down(): void
    {
        if (DB::table('sales_document_corrections')->exists()) {
            throw new RuntimeException('There are corrected invoices. Their older versions would be lost, and the older code would return their stock twice.');
        }

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'note']);
        });
        Schema::dropIfExists('sales_document_corrections');
    }
};
