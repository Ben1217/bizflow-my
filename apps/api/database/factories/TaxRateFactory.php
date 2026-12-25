<?php

namespace Database\Factories;

use App\Enums\TaxType;
use App\Models\TaxRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates the rate in the current company, so a test has to set one first.
 *
 * @extends Factory<TaxRate>
 */
class TaxRateFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->words(3, true),
            'tax_type_code' => TaxType::ServiceTax,
            'percentage' => '8.00',
            'is_exempt' => false,
            'exemption_reason' => null,
        ];
    }
}
