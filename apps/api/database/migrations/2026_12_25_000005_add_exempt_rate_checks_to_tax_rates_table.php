<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * LHDN's tax type E and the exempt flag always go together, and an exempt rate charges nothing.
     * Also stops bulk updates and scripts, which skip the form validation.
     */
    public function up(): void
    {
        // One statement, so that MySQL adds both checks or neither.
        DB::statement(<<<'SQL'
            ALTER TABLE tax_rates
            ADD CONSTRAINT tax_rates_exempt_type_check CHECK ((tax_type_code = 'E') = (is_exempt = 1)),
            ADD CONSTRAINT tax_rates_exempt_percentage_check CHECK (is_exempt = 0 OR percentage = 0)
            SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE tax_rates
            DROP CHECK tax_rates_exempt_type_check,
            DROP CHECK tax_rates_exempt_percentage_check
            SQL);
    }
};
