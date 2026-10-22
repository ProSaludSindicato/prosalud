<?php

namespace Tests\Feature;

use App\Enums\HabilitationDocumentStatus;
use App\Enums\HabilitationExtractionStatus;
use App\Jobs\ProcessHabilitationDocumentJob;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationDocument;
use App\Models\HabilitationInsurer;
use App\Models\HabilitationMinInsuredAmount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProcessHabilitationDocumentJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['habilitation.extractor' => 'mock']);

        HabilitationCourseType::factory()->create(['name' => 'Código Fucsia', 'code' => 'CODIGO_FUCSIA', 'validity_months' => 36]);
        HabilitationInsurer::factory()->create(['name' => 'Seguros del Estado']);
        HabilitationMinInsuredAmount::factory()->create(['process' => 'AUXILIAR', 'min_amount' => 400_000_000]);
    }

    public function test_valid_course_is_prevalidated_with_extracted_data(): void
    {
        $document = HabilitationDocument::factory()->create(['file_original_name' => 'fucsia.pdf']);

        ProcessHabilitationDocumentJob::dispatchSync($document->id);

        $document->refresh();
        $this->assertSame(HabilitationDocumentStatus::PreValidated, $document->status);
        $this->assertSame(HabilitationExtractionStatus::Completed, $document->extraction_status);
        $this->assertSame('Código Fucsia', $document->extracted_data['course_name']);
        $this->assertSame('CODIGO_FUCSIA', $document->extracted_data['course_type_code']);
        $this->assertSame([], $document->validation_issues);
        $this->assertSame(['processing_started', 'validated'], $document->logs()->reorder('id')->pluck('action')->all());
    }

    public function test_policy_with_inconsistent_data_needs_review(): void
    {
        $document = HabilitationDocument::factory()->policy()->create([
            'file_original_name' => 'poliza-inconsistente.pdf',
            'process' => 'AUXILIAR DE ENFERMERIA',
        ]);

        ProcessHabilitationDocumentJob::dispatchSync($document->id);

        $document->refresh();
        $this->assertSame(HabilitationDocumentStatus::NeedsReview, $document->status);
        $this->assertEqualsCanonicalizing(['insufficient_amount', 'expired'], array_column($document->validation_issues, 'code'));
    }

    public function test_failed_extraction_leaves_document_for_manual_review(): void
    {
        $document = HabilitationDocument::factory()->create(['file_original_name' => 'fallo.pdf']);

        ProcessHabilitationDocumentJob::dispatchSync($document->id);

        $document->refresh();
        $this->assertSame(HabilitationDocumentStatus::NeedsReview, $document->status);
        $this->assertSame(HabilitationExtractionStatus::Failed, $document->extraction_status);
        $this->assertSame('extraction_failed', $document->validation_issues[0]['code']);
    }

    public function test_already_reviewed_documents_are_not_reprocessed(): void
    {
        $document = HabilitationDocument::factory()->approved()->create();

        ProcessHabilitationDocumentJob::dispatchSync($document->id);

        $this->assertSame(HabilitationDocumentStatus::Approved, $document->refresh()->status);
        $this->assertSame(0, $document->logs()->count());
    }
}
