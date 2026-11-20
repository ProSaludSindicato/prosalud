<?php

namespace Tests\Feature;

use App\Enums\HabilitationDocumentStatus;
use App\Jobs\ProcessHabilitationDocumentJob;
use App\Mail\HabilitationDocumentReceived;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationDocument;
use App\Services\Habilitation\HabilitationAffiliateProfileService;
use App\Services\VoterSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HabilitationDocumentUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('prosalud-private');
        Mail::fake();
        Queue::fake();

        $this->mock(HabilitationAffiliateProfileService::class)
            ->shouldReceive('resolve')
            ->andReturn(['process' => 'AUXILIAR DE ENFERMERIA', 'hospital' => 'HMFS - BELLO']);
    }

    private function affiliateToken(string $documentNumber = '1234567'): string
    {
        $sessions = app(VoterSessionService::class);

        return $sessions->issue('CC', $documentNumber, '', $sessions->affiliateDataUpdateScope());
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'kind' => 'course',
            'full_name' => 'MARIA PEREZ GOMEZ',
            'email' => 'maria@example.com',
            'files' => [UploadedFile::fake()->create('codigo-fucsia.pdf', 300, 'application/pdf')],
        ], $overrides);
    }

    public function test_affiliate_uploads_documents_with_a_valid_session(): void
    {
        $response = $this->withHeader(VoterSessionService::HEADER, $this->affiliateToken())
            ->post('/api/habilitation/documents', $this->payload([
                'files' => [
                    UploadedFile::fake()->create('rcp.pdf', 200, 'application/pdf'),
                    UploadedFile::fake()->image('fucsia.jpg'),
                ],
            ]), ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.status', 'in_review');

        $this->assertDatabaseCount('habilitation_documents', 2);
        $document = HabilitationDocument::query()->first();
        $this->assertSame('1234567', $document->document_number);
        $this->assertSame('AUXILIAR DE ENFERMERIA', $document->process);
        $this->assertSame('HMFS - BELLO', $document->hospital);
        $this->assertSame(HabilitationDocumentStatus::Received, $document->status);
        Storage::disk('prosalud-private')->assertExists($document->file_path);
        $this->assertDatabaseHas('habilitation_document_logs', ['habilitation_document_id' => $document->id, 'action' => 'uploaded']);

        Queue::assertPushed(ProcessHabilitationDocumentJob::class, 2);
        Mail::assertQueued(HabilitationDocumentReceived::class, 2);
    }

    public function test_upload_without_session_token_is_rejected(): void
    {
        $this->post('/api/habilitation/documents', $this->payload(), ['Accept' => 'application/json'])
            ->assertUnauthorized()
            ->assertJsonPath('error_code', 'AFFILIATE_SESSION_INVALID');

        $this->assertDatabaseCount('habilitation_documents', 0);
    }

    public function test_upload_with_token_from_another_scope_is_rejected(): void
    {
        $sessions = app(VoterSessionService::class);
        $token = $sessions->issue('CC', '1234567', '', $sessions->candidateScope('2026'));

        $this->withHeader(VoterSessionService::HEADER, $token)
            ->post('/api/habilitation/documents', $this->payload(), ['Accept' => 'application/json'])
            ->assertUnauthorized();
    }

    public function test_upload_validates_file_type_and_required_fields(): void
    {
        $this->withHeader(VoterSessionService::HEADER, $this->affiliateToken())
            ->post('/api/habilitation/documents', [
                'kind' => 'diploma',
                'files' => [UploadedFile::fake()->create('script.exe', 10, 'application/octet-stream')],
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['kind', 'full_name', 'email', 'files.0']);
    }

    public function test_upload_rejects_files_over_the_size_limit(): void
    {
        config(['habilitation.max_file_size_kb' => 100]);

        $this->withHeader(VoterSessionService::HEADER, $this->affiliateToken())
            ->post('/api/habilitation/documents', $this->payload([
                'files' => [UploadedFile::fake()->create('grande.pdf', 500, 'application/pdf')],
            ]), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['files.0']);
    }

    public function test_affiliate_only_sees_their_own_documents(): void
    {
        HabilitationDocument::factory()->create(['document_number' => '1234567']);
        HabilitationDocument::factory()->approved()->create(['document_number' => '1234567']);
        HabilitationDocument::factory()->create(['document_number' => '7654321']);

        $this->withHeader(VoterSessionService::HEADER, $this->affiliateToken())
            ->getJson('/api/habilitation/my-documents')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.status', 'approved')
            ->assertJsonMissingPath('data.0.extracted_data');
    }

    public function test_catalog_lists_only_active_course_types(): void
    {
        HabilitationCourseType::factory()->create(['name' => 'Código Fucsia']);
        HabilitationCourseType::factory()->create(['name' => 'Curso inactivo', 'is_active' => false]);

        $this->getJson('/api/habilitation/catalog')
            ->assertOk()
            ->assertJsonCount(1, 'data.course_types')
            ->assertJsonPath('data.course_types.0.name', 'Código Fucsia');
    }
}
