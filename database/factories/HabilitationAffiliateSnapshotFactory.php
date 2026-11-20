<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\HabilitationAffiliateSnapshot>
 */
class HabilitationAffiliateSnapshotFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'document_type' => 'CC',
            'document_number' => (string) fake()->unique()->numberBetween(10_000_000, 1_199_999_999),
            'full_name' => strtoupper(fake()->name()),
            'email' => fake()->safeEmail(),
            'hospital' => 'HMFS - BELLO',
            'process' => 'AUXILIAR DE ENFERMERIA - URGENCIAS',
            'synced_at' => now(),
        ];
    }
}
