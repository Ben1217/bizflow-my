<?php

namespace Database\Factories;

use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates an empty draft in the current company, so a test has to set one first.
 *
 * @extends Factory<SalesDocument>
 */
class SalesDocumentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'total_excluding_tax' => '0',
            'total_tax' => '0',
            'total_including_tax' => '0',
            'rounding' => '0',
            'total_payable' => '0',
            'created_by' => User::factory(),
        ];
    }
}
