<?php

namespace Database\Factories;

use App\Enums\HabilitationDocumentKind;
use App\Models\HabilitationAffiliateSnapshot;
use App\Models\HabilitationExpiration;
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

    /**
     * Como en la sincronización real, cada vencimiento pertenece a un afiliado sincronizado (activo, salvo que ya exista).
     */
    public function configure(): static
    {
        return $this->afterCreating(function (HabilitationExpiration $expiration) {
            HabilitationAffiliateSnapshot::query()->firstOrCreate(
                ['document_number' => $expiration->document_number],
                [
                    'document_type' => $expiration->document_type,
                    'full_name' => $expiration->full_name,
                    'email' => $expiration->email,
                    'has_active_agreement' => true,
                    'synced_at' => $expiration->synced_at ?? now(),
                ],
            );
        });
    }
}
