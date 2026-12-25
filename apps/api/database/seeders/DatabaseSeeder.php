<?php

namespace Database\Seeders;

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        DB::transaction(function (): void {
            // Nobody logs in with this account, so its password is random and never shown.
            $owner = User::firstOrCreate(
                ['email' => DevelopmentActor::EMAIL],
                ['name' => 'Demo Owner', 'password' => Str::random(40)],
            );

            if ($owner->companies()->doesntExist()) {
                $company = Company::create(['name' => 'Demo Company Sdn. Bhd.']);
                $owner->companies()->attach($company, ['role' => CompanyRole::Owner]);
            }
        });

        // For companies made before default tax rates existed.
        $this->call(DefaultTaxRateSeeder::class);
        $this->call(DemoDataSeeder::class);
    }
}
