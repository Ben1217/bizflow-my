<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\TaxRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates the product in the current company, so a test has to set one first.
 *
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sku' => fake()->unique()->bothify('SKU-#####'),
            'name' => fake()->words(3, true),
            'unit_code' => 'C62',
            'unit_price' => '10.0000',
            'default_tax_rate_id' => TaxRate::factory(),
            'classification_code' => '022',
            'track_stock' => false,
        ];
    }
}
