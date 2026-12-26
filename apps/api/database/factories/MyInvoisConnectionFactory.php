<?php

namespace Database\Factories;

use App\Models\MyInvoisConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MyInvoisConnection>
 */
class MyInvoisConnectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'client_id' => fake()->uuid(),
            'client_secret_1' => fake()->uuid(),
            'client_secret_2' => fake()->uuid(),
            'last_verified_at' => now(),
        ];
    }
}
