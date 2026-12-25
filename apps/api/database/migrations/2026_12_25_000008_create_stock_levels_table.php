<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The current stock of each product. It always equals the sum of the product's stock_movements.
     */
    public function up(): void
    {
        Schema::create('stock_levels', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('product_id');

            // Larger than one change can be, so that many changes together still fit. Negative when the company allows it.
            $table->decimal('quantity', 19, 4);
            $table->timestamps();

            $table->unique(['company_id', 'product_id']);

            // Includes the company, so the database itself refuses a product of another company.
            $table->foreign(['company_id', 'product_id'])
                ->references(['company_id', 'id'])->on('products')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_levels');
    }
};
