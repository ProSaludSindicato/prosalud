<?php

namespace Database\Factories;

use App\Enums\HabilitationDocumentKind;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\HabilitationExpiration>
 */
class HabilitationExpirationFactory extends Factory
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
            'kind' => HabilitationDocumentKind::Course,
            'item_name' => 'Código Fucsia',
            'expires_at' => now()->addDays(30)->toDateString(),
            'synced_at' => now(),
        ];
    }
}
