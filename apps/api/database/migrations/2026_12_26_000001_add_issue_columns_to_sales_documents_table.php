<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Filled in when the document is issued, and empty on a draft.
     */
    public function up(): void
    {
        Schema::table('sales_documents', function (Blueprint $table) {
            // Copies, so that a later change of the company or customer does not change the document.
            $table->json('company_snapshot')->nullable()->after('version');

            // Encrypted, because it holds the customer's ID number. That is why it is not a JSON column.
            $table->text('customer_snapshot')->nullable()->after('company_snapshot');

            // The Idempotency-Key of the request that issued it, so that a repeated request does not issue again.
            $table->string('issue_key', 100)->nullable()->after('customer_snapshot');

            $table->unique(['company_id', 'issue_key']);
        });
    }

    public function down(): void
    {
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'issue_key']);
            $table->dropColumn(['company_snapshot', 'customer_snapshot', 'issue_key']);
        });
    }
};
