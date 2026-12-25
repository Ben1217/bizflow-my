<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every change of stock. Rows are only ever added.
     */
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('product_id');
            $table->string('reason', 20);

            // What was added, or taken away when negative.
            $table->decimal('quantity', 19, 4);
            $table->decimal('level_after', 19, 4);
            $table->string('note', 300)->nullable();

            // Empty for changes that no user made, such as the demo data.
            $table->foreignUlid('user_id')->nullable()->index()->constrained()->restrictOnDelete();

            // Microseconds, so that two changes in the same second keep their order.
            $table->timestamp('created_at', 6);

            $table->index(['company_id', 'product_id', 'created_at']);

            // Includes the company, so the database itself refuses a product of another company.
            $table->foreign(['company_id', 'product_id'])
                ->references(['company_id', 'id'])->on('products')
                ->restrictOnDelete();
        });

        // A stocktake that finds the expected quantity is worth recording. Any other change of 0 is a mistake.
        DB::statement(<<<'SQL'
            ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_quantity_check
            CHECK (quantity <> 0 OR reason = 'stocktake')
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
