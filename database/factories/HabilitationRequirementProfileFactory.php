<?php

namespace Database\Factories;

use App\Models\HabilitationHospital;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\HabilitationRequirementProfile>
 */
class HabilitationRequirementProfileFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'habilitation_hospital_id' => HabilitationHospital::factory(),
            'name' => strtoupper(fake()->unique()->jobTitle()),
            'process_aliases' => [],
        ];
    }
}
