<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Only makes room. "company-details:encrypt" encrypts the values, because it can check them and take everything back.
 */
return new class extends Migration
{
    private const ENCRYPTED_LENGTH = 512;

    private const COLUMNS = [['companies', 'tin'], ['companies', 'registration_number'], ['sales_documents', 'company_snapshot']];

    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // The same TIN is encrypted differently each time, so an index cannot find it.
            $table->dropIndex(['tin']);
            $table->string('tin', self::ENCRYPTED_LENGTH)->nullable()->change();
            $table->string('registration_number', self::ENCRYPTED_LENGTH)->nullable()->change();
        });
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->text('company_snapshot')->nullable()->change();
        });
    }

    public function down(): void
    {
        $this->refuseWhileEncrypted();

        Schema::table('sales_documents', function (Blueprint $table) {
            $table->json('company_snapshot')->nullable()->change();
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->string('tin', 14)->nullable()->change();
            $table->string('registration_number', 20)->nullable()->change();
            $table->index('tin');
        });
    }

    private function refuseWhileEncrypted(): void
    {
        foreach (self::COLUMNS as [$table, $column]) {
            foreach (DB::table($table)->whereNotNull($column)->select(['id', $column])->lazyById() as $row) {
                if (Encrypter::appearsEncrypted($row->{$column})) {
                    throw new RuntimeException("{$table}.{$column} is still encrypted. Run company-details:encrypt --undo first.");
                }
            }
        }
    }
};
