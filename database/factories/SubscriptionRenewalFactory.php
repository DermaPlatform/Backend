<?php

namespace Database\Factories;

use App\Enums\PaymentStatus;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SubscriptionRenewal>
 */
class SubscriptionRenewalFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'doctor_id' => User::factory()->doctor(),
            'months' => 1,
            'receipt_path' => config('beauty.subscriptions.renewal_directory').'/'.fake()->uuid().'.jpg',
            'method' => 'bank_transfer',
            'reference' => fake()->numerify('TRX-######'),
            'status' => PaymentStatus::Submitted,
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (): array => [
            'status' => PaymentStatus::Verified,
            'reviewed_by' => User::factory()->admin(),
            'reviewed_at' => now(),
        ]);
    }
}
