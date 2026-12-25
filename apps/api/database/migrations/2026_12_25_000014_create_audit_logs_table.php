<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who did what to which record. Rows are only ever added, and hold no personal data.
     */
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->restrictOnDelete();

            // Empty for actions that no user started, such as a queued job.
            $table->foreignUlid('user_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->string('action', 50);

            // Not a foreign key, because the log outlives the record.
            $table->string('subject_type', 50);
            $table->ulid('subject_id');
            $table->json('details')->nullable();

            // Microseconds, so that two actions in the same second keep their order.
            $table->timestamp('created_at', 6);

            $table->index(['company_id', 'subject_type', 'subject_id', 'created_at'], 'audit_logs_subject_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
