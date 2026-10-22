<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\HabilitationCourseType>
 */
class HabilitationCourseTypeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Curso '.fake()->unique()->words(2, true),
            'code' => strtoupper(fake()->unique()->bothify('CUR-###??')),
            'aliases' => [],
            'has_expiration' => true,
            'validity_months' => 24,
            'is_active' => true,
        ];
    }

    public function withoutExpiration(): static
    {
        return $this->state(fn () => ['has_expiration' => false, 'validity_months' => null]);
    }
}
