<?php

namespace Database\Factories;

use App\Models\Service;
use App\Models\User;
use App\Models\WaitlistEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WaitlistEntry>
 */
class WaitlistEntryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'patient_id' => User::factory()->patient(),
            'doctor_id' => User::factory()->doctor(),
            'service_id' => Service::factory(),
            'date' => now(config('beauty.clinic_timezone'))->addDays(3)->toDateString(),
            'notified_at' => null,
        ];
    }

    public function notified(): static
    {
        return $this->state(fn (): array => ['notified_at' => now()]);
    }
}
