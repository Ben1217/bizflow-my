<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->stopIfUserIdsAreInUse();

        Schema::table('users', function (Blueprint $table) {
            $table->ulid('id')->change();
        });

        Schema::table('sessions', function (Blueprint $table) {
            $table->foreignUlid('user_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        $this->stopIfUserIdsAreInUse();

        Schema::table('sessions', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->change();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->id()->change();
        });
    }

    // Numbers are not valid ULIDs and ULIDs are not numbers, so existing IDs cannot be converted.
    private function stopIfUserIdsAreInUse(): void
    {
        if (DB::table('users')->exists() || DB::table('sessions')->whereNotNull('user_id')->exists()) {
            throw new RuntimeException('Cannot change the type of users.id while users or signed-in sessions exist.');
        }
    }
};
