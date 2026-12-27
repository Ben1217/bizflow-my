<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What LHDN says about a document after it took it. The reasons of an invalid one go into the encrypted errors.
     */
    public function up(): void
    {
        Schema::table('myinvois_submissions', function (Blueprint $table) {
            $table->timestamp('validated_at')->nullable()->after('answered_at');

            // Only a valid document has one. It is a part of the public link, which the QR code will hold.
            $table->string('long_id')->nullable()->after('document_uuid');
        });
    }

    public function down(): void
    {
        Schema::table('myinvois_submissions', function (Blueprint $table) {
            $table->dropColumn(['validated_at', 'long_id']);
        });
    }
};
