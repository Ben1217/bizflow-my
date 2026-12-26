<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Creates the payment in the current company, so a test has to set one first and name the invoice.
 *
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'amount' => '10.00',
            'paid_on' => '2026-12-26',
            'method' => PaymentMethod::Cash,
            'payment_key' => (string) Str::uuid(),
            'created_by' => User::factory(),
        ];
    }
}
