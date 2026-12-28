<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_documents', function (Blueprint $table) {
            // The version that the user confirmed, so that the same key with another version can be refused.
            $table->unsignedInteger('issue_version')->nullable()->after('issue_key');

            // When it was issued, or sent again by the user. Empty on older invoices, which are never sent by themselves.
            $table->timestamp('queued_at')->nullable()->after('issue_version');

            // When the watchdog last started a lost job again.
            $table->timestamp('resumed_at')->nullable()->after('queued_at');
        });

        // Issuing adds one to the version, and nothing changes it later.
        DB::table('sales_documents')->whereNotNull('issue_key')->update(['issue_version' => DB::raw('version - 1')]);
    }

    public function down(): void
    {
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->dropColumn(['issue_version', 'queued_at', 'resumed_at']);
        });
    }
};
