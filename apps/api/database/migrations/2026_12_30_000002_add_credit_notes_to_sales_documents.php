<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A credit note is a sales document of its own, which points to its invoice, and each of its lines to the line that
     * it credits.
     */
    public function up(): void
    {
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->foreignUlid('original_document_id')->nullable()->after('number');
            $table->string('note_reason', 300)->nullable()->after('original_document_id');

            // Includes the company, so the database itself refuses an invoice of another company.
            $table->foreign(['company_id', 'original_document_id'])
                ->references(['company_id', 'id'])->on('sales_documents')
                ->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE sales_documents ADD CONSTRAINT sales_documents_note_check
            CHECK ((type = 'invoice') = (original_document_id IS NULL) AND (type = 'invoice') = (note_reason IS NULL))
            SQL);

        Schema::table('sales_document_lines', function (Blueprint $table) {
            $table->foreignUlid('original_line_id')->nullable()->after('position');

            // Whether the goods of a credited quantity came back. Empty when only an amount was credited.
            $table->boolean('goods_returned')->nullable()->after('original_line_id');

            // The foreign key below needs it.
            $table->unique(['company_id', 'id']);
            $table->foreign(['company_id', 'original_line_id'])
                ->references(['company_id', 'id'])->on('sales_document_lines')
                ->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE sales_document_lines ADD CONSTRAINT sales_document_lines_returned_check
            CHECK (goods_returned IS NULL OR original_line_id IS NOT NULL)
            SQL);
    }

    public function down(): void
    {
        if (DB::table('sales_documents')->where('type', '!=', 'invoice')->exists()) {
            throw new RuntimeException('There are credit notes, which the older code would treat as invoices.');
        }

        DB::statement('ALTER TABLE sales_document_lines DROP CONSTRAINT sales_document_lines_returned_check');
        Schema::table('sales_document_lines', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'original_line_id']);
            // MySQL made this index for the foreign key, under the same name.
            $table->dropIndex('sales_document_lines_company_id_original_line_id_foreign');
            $table->dropUnique(['company_id', 'id']);
            $table->dropColumn(['original_line_id', 'goods_returned']);
        });

        DB::statement('ALTER TABLE sales_documents DROP CONSTRAINT sales_documents_note_check');
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'original_document_id']);
            $table->dropIndex('sales_documents_company_id_original_document_id_foreign');
            $table->dropColumn(['original_document_id', 'note_reason']);
        });
    }
};
