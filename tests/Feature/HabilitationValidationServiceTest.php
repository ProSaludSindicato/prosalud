<?php

namespace Tests\Feature;

use App\Models\HabilitationCourseType;
use App\Models\HabilitationDocument;
use App\Models\HabilitationInsurer;
use App\Models\HabilitationMinInsuredAmount;
use App\Services\Habilitation\HabilitationValidationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HabilitationValidationServiceTest extends TestCase
{
    use RefreshDatabase;

    private HabilitationValidationService $service;

    protected function setUp(): void
    {
        parent::setUp();

        HabilitationCourseType::factory()->create(['name' => 'Soporte Vital Básico', 'code' => 'SVB', 'aliases' => ['RCP'], 'validity_months' => 24]);
        HabilitationCourseType::factory()->withoutExpiration()->create(['name' => 'Manejo de residuos', 'code' => 'RES']);
        HabilitationInsurer::factory()->create(['name' => 'Seguros del Estado', 'aliases' => ['Seguros del Estado S.A.']]);
        HabilitationMinInsuredAmount::factory()->create(['process' => 'AUXILIAR', 'min_amount' => 400_000_000]);
        HabilitationMinInsuredAmount::factory()->create(['process' => 'MEDICO', 'min_amount' => 700_000_000]);

        $this->service = app(HabilitationValidationService::class);
    }

    private function course(array $overrides = []): array
    {
        return array_merge([
            'course_name' => 'Curso de RCP básico',
            'holder_name' => 'MARIA PEREZ GOMEZ',
            'holder_document' => '1234567',
            'issued_at' => now()->subMonth()->toDateString(),
            'expires_at' => now()->addYear()->toDateString(),
        ], $overrides);
    }

    private function policy(array $overrides = []): array
    {
        return array_merge([
            'insurer' => 'SEGUROS DEL ESTADO S.A.',
            'insured_name' => 'Maria Perez Gomez',
            'insured_document' => '1.234.567',
            'insured_amount' => 450_000_000,
            'issued_at' => now()->subMonth()->toDateString(),
            'expires_at' => now()->addYear()->toDateString(),
        ], $overrides);
    }

    private function codes(HabilitationDocument $document, array $data): array
    {
        return array_column($this->service->validate($document, $data), 'code');
    }

    public function test_valid_course_matched_by_alias_has_no_issues(): void
    {
        $document = HabilitationDocument::factory()->make(['document_number' => '1234567', 'full_name' => 'MARIA PEREZ GOMEZ']);

        $this->assertSame([], $this->codes($document, $this->course()));
    }

    public function test_file_with_several_certificates_is_flagged_for_review(): void
    {
        $document = HabilitationDocument::factory()->make(['document_number' => '1234567', 'full_name' => 'MARIA PEREZ GOMEZ']);

        $this->assertSame(['multiple_certificates'], $this->codes($document, $this->course(['other_certificates' => 'Curso de Código Fucsia'])));
    }

    public function test_course_detects_unknown_course_document_mismatch_and_expiration(): void
    {
        $document = HabilitationDocument::factory()->make(['document_number' => '1234567', 'full_name' => 'MARIA PEREZ GOMEZ']);

        $codes = $this->codes($document, $this->course([
            'course_name' => 'Curso de cocina',
            'holder_document' => '999',
            'expires_at' => now()->subDay()->toDateString(),
        ]));

        $this->assertEqualsCanonicalizing(['unknown_course', 'document_mismatch', 'expired'], $codes);
    }

    public function test_course_without_expiration_in_catalog_does_not_require_expiration_date(): void
    {
        $document = HabilitationDocument::factory()->make(['document_number' => '1234567', 'full_name' => 'MARIA PEREZ GOMEZ']);

        $this->assertSame([], $this->codes($document, $this->course(['course_name' => 'Manejo de residuos', 'expires_at' => null])));
    }

    public function test_enrich_calculates_expiration_from_course_validity(): void
    {
        $document = HabilitationDocument::factory()->make();

        $data = $this->service->enrich($document, $this->course(['issued_at' => '2026-01-10', 'expires_at' => null]));

        $this->assertSame('SVB', $data['course_type_code']);
        $this->assertSame('2028-01-10', $data['expires_at']);
        $this->assertTrue($data['expires_at_calculated']);
    }

    public function test_valid_policy_uses_partial_process_match_and_insurer_alias(): void
    {
        $document = HabilitationDocument::factory()->policy()->make([
            'document_number' => '1234567',
            'full_name' => 'MARIA PEREZ GOMEZ',
            'process' => 'AUXILIAR DE ENFERMERIA',
        ]);

        $this->assertSame([], $this->codes($document, $this->policy()));
    }

    public function test_policy_with_amount_below_process_minimum_is_flagged(): void
    {
        $document = HabilitationDocument::factory()->policy()->make([
            'document_number' => '1234567',
            'full_name' => 'MARIA PEREZ GOMEZ',
            'process' => 'MEDICO GENERAL',
        ]);

        $this->assertSame(['insufficient_amount'], $this->codes($document, $this->policy()));
    }

    public function test_policy_flags_unknown_insurer_missing_process_and_name_mismatch(): void
    {
        $document = HabilitationDocument::factory()->policy()->make([
            'document_number' => '1234567',
            'full_name' => 'MARIA PEREZ GOMEZ',
            'process' => null,
        ]);

        $codes = $this->codes($document, $this->policy(['insurer' => 'Aseguradora Desconocida', 'insured_name' => 'CARLOS RODRIGUEZ']));

        $this->assertEqualsCanonicalizing(['unknown_insurer', 'process_unknown', 'name_mismatch'], $codes);
    }

    public function test_policy_for_process_without_configured_amount_is_flagged(): void
    {
        $document = HabilitationDocument::factory()->policy()->make([
            'document_number' => '1234567',
            'full_name' => 'MARIA PEREZ GOMEZ',
            'process' => 'BACTERIOLOGO',
        ]);

        $this->assertSame(['process_without_min_amount'], $this->codes($document, $this->policy()));
    }
}
