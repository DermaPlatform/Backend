<?php

namespace Database\Factories;

use App\Enums\ApplicationStatus;
use App\Models\DoctorApplication;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DoctorApplication>
 */
class DoctorApplicationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'د. '.fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '0599'.fake()->unique()->numerify('######'),
            'specialty' => 'طب التجميل',
            'clinic_name' => fake()->company(),
            'city' => 'غزة',
            'message' => fake()->sentence(),
            'status' => ApplicationStatus::Pending,
        ];
    }
}
