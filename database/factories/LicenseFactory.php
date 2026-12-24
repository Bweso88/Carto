<?php

namespace Database\Factories;

use App\Enums\BillingPeriod;
use App\Enums\LicenseType;
use App\Models\License;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<License> */
class LicenseFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => ucfirst(fake()->unique()->words(2, true)).' '.fake()->randomElement(['Enterprise', 'Standard', 'Pro']),
            'reference' => 'CT-'.fake()->unique()->numerify('2026-####'),
            'type' => LicenseType::Subscription,
            'quantity' => fake()->numberBetween(5, 500),
            'metric' => 'utilisateurs',
            'cost' => fake()->numberBetween(100, 50000) * 1000,
            'currency' => 'XAF',
            'billing_period' => BillingPeriod::Annual,
            'starts_at' => License::today()->subYear(),
            'expires_at' => License::today()->addMonths(6),
        ];
    }

    public function expiringIn(int $days): static
    {
        return $this->state(['expires_at' => License::today()->addDays($days)]);
    }

    public function perpetual(): static
    {
        return $this->state(['type' => LicenseType::Perpetual, 'expires_at' => null, 'billing_period' => BillingPeriod::Once]);
    }
}
