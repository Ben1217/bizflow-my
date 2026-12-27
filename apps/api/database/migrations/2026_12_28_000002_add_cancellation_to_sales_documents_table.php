<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An invoice that was cancelled, or that LHDN was asked to cancel without a clear answer yet.
     */
    public function up(): void
    {
        Schema::table('sales_documents', function (Blueprint $table) {
            // As long as LHDN allows.
            $table->string('cancel_reason', 300)->nullable()->after('issue_key');

            // Set just before LHDN is asked. While there is no answer, LHDN may or may not have cancelled it.
            $table->timestamp('cancel_requested_at')->nullable()->after('cancel_reason');
            $table->timestamp('cancelled_at')->nullable()->after('cancel_requested_at');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE sales_documents ADD CONSTRAINT sales_documents_cancelled_check
            CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL))
            SQL);
    }

    public function down(): void
    {
        if (DB::table('sales_documents')->where('status', 'cancelled')->exists()) {
            throw new RuntimeException('There are cancelled invoices, which the older code cannot read.');
        }

        DB::statement('ALTER TABLE sales_documents DROP CONSTRAINT sales_documents_cancelled_check');
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->dropColumn(['cancel_reason', 'cancel_requested_at', 'cancelled_at']);
        });
    }
};
