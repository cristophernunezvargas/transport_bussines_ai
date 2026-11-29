<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Trip;
use App\Models\TripCharge;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TripCharge>
 */
class TripChargeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'trip_id' => Trip::factory(),
            'customer_id' => Customer::factory(),
            'amount' => fake()->randomFloat(2, 10000, 200000),
            'description' => null,
        ];
    }
}
