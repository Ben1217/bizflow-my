<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lets other tables point to a product together with its company, so that both must match.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unique(['company_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'id']);
        });
    }
};
