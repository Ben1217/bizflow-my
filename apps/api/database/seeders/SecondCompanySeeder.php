<?php

namespace Database\Seeders;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * For testing tenant isolation only, so DatabaseSeeder does not call it. Run it by name:
 * php artisan db:seed --class=SecondCompanySeeder
 */
class SecondCompanySeeder extends Seeder
{
    use WithoutModelEvents;

    public const EMAIL = 'second-owner@bizflow.test';

    public function run(): void
    {
        DB::transaction(function (): void {
            // Nobody logs in with this account, so its password is random and never shown.
            $owner = User::firstOrCreate(
                ['email' => self::EMAIL],
                ['name' => 'Second Owner', 'password' => Str::random(40)],
            );

            if ($owner->companies()->doesntExist()) {
                $company = Company::create(['name' => 'Second Company Sdn. Bhd.']);
                $owner->companies()->attach($company, ['role' => CompanyRole::Owner]);
            }
        });
    }
}
