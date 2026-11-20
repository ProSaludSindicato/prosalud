<?php

namespace Database\Factories;

use App\Enums\HabilitationDocumentKind;
use App\Enums\HabilitationDocumentStatus;
use App\Enums\HabilitationExtractionStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\HabilitationDocument>
 */
class HabilitationDocumentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => HabilitationDocumentKind::Course,
            'document_type' => 'CC',
            'document_number' => (string) fake()->numberBetween(10_000_000, 1_199_999_999),
            'full_name' => strtoupper(fake()->name()),
            'email' => fake()->safeEmail(),
            'process' => 'AUXILIAR DE ENFERMERIA',
            'file_disk' => 'prosalud-private',
            'file_path' => 'habilitation/'.fake()->uuid().'.pdf',
            'file_original_name' => 'certificado.pdf',
            'file_mime' => 'application/pdf',
            'file_size' => 120_000,
            'status' => HabilitationDocumentStatus::Received,
            'extraction_status' => HabilitationExtractionStatus::Pending,
        ];
    }

    public function policy(): static
    {
        return $this->state(fn () => ['kind' => HabilitationDocumentKind::Policy]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function preValidated(array $data = []): static
    {
        return $this->state(fn () => [
            'status' => HabilitationDocumentStatus::PreValidated,
            'extraction_status' => HabilitationExtractionStatus::Completed,
            'extracted_data' => $data ?: [
                'course_prosanet_id' => 4,
                'course_name' => 'CODIGO FUCSIA (ATENCION A VICTIMAS DE VIOLENCIA SEXUAL)',
                'issued_at' => now()->subMonth()->toDateString(),
                'expires_at' => now()->addYear()->toDateString(),
            ],
            'validation_issues' => [],
        ]);
    }

    public function approved(): static
    {
        return $this->preValidated()->state(fn () => [
            'status' => HabilitationDocumentStatus::Approved,
            'reviewed_at' => now(),
        ]);
    }
}
