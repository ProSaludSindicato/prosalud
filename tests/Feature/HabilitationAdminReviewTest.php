<?php

namespace Tests\Feature;

use App\Enums\HabilitationDocumentStatus;
use App\Jobs\ProcessHabilitationDocumentJob;
use App\Mail\HabilitationDocumentReviewed;
use App\Models\ApiToken;
use App\Models\HabilitationDocument;
use App\Models\HabilitationMinInsuredAmount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class HabilitationAdminReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        Mail::fake();
    }

    private function actingAsApiUser(User $user): void
    {
        $plainToken = 'test-plain-'.Str::random(48);
        ApiToken::query()->create([
            'user_id' => $user->id,
            'name' => 'phpunit',
            'token' => hash('sha256', $plainToken),
            'expires_at' => now()->addDay(),
        ]);

        $this->withCredentials()->withUnencryptedCookie('prosalud_auth_token', $plainToken);
    }

    private function userWith(string ...$permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo($permissions);

        return $user;
    }

    public function test_listing_requires_habilitation_permission(): void
    {
        $this->actingAsApiUser($this->userWith('requests.view'));

        $this->getJson('/api/admin/habilitation/documents')->assertForbidden();
    }

    public function test_viewer_can_list_and_filter_documents(): void
    {
        HabilitationDocument::factory()->preValidated()->create(['document_number' => '111']);
        HabilitationDocument::factory()->approved()->create(['document_number' => '222']);

        $this->actingAsApiUser($this->userWith('habilitation.view'));

        $this->getJson('/api/admin/habilitation/documents?status=approved')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.document_number', '222')
            ->assertJsonPath('summary.approved', 1);

        $this->getJson('/api/admin/habilitation/documents?search=111')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_documents_are_grouped_by_affiliate_with_the_latest_submission_first(): void
    {
        HabilitationDocument::factory()->preValidated()->create(['document_number' => '111', 'full_name' => 'ANA']);
        HabilitationDocument::factory()->preValidated()->create(['document_number' => '222', 'full_name' => 'LUIS']);
        HabilitationDocument::factory()->preValidated()->create(['document_number' => '111', 'full_name' => 'ANA']);
        HabilitationDocument::factory()->approved()->create(['document_number' => '111', 'full_name' => 'ANA']);

        $this->actingAsApiUser($this->userWith('habilitation.view'));

        $this->getJson('/api/admin/habilitation/document-groups')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.document_number', '111')
            ->assertJsonPath('data.0.total', 3)
            ->assertJsonCount(3, 'data.0.documents')
            ->assertJsonPath('data.0.status_counts.pre_validated', 2)
            ->assertJsonPath('data.0.status_counts.approved', 1)
            ->assertJsonPath('data.1.document_number', '222')
            ->assertJsonCount(1, 'data.1.documents');
    }

    public function test_grouped_documents_only_include_those_matching_the_filters(): void
    {
        HabilitationDocument::factory()->preValidated()->create(['document_number' => '111']);
        HabilitationDocument::factory()->approved()->create(['document_number' => '111']);
        HabilitationDocument::factory()->approved()->create(['document_number' => '222']);

        $this->actingAsApiUser($this->userWith('habilitation.view'));

        $this->getJson('/api/admin/habilitation/document-groups?status=pre_validated')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.total', 1)
            ->assertJsonCount(1, 'data.0.documents')
            ->assertJsonPath('data.0.documents.0.status', 'pre_validated');

        $this->getJson('/api/admin/habilitation/document-groups?search=222')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.document_number', '222');
    }

    public function test_grouped_listing_requires_habilitation_permission(): void
    {
        $this->actingAsApiUser($this->userWith('requests.view'));

        $this->getJson('/api/admin/habilitation/document-groups')->assertForbidden();
    }

    public function test_viewer_cannot_approve(): void
    {
        $document = HabilitationDocument::factory()->preValidated()->create();
        $this->actingAsApiUser($this->userWith('habilitation.view'));

        $this->postJson("/api/admin/habilitation/documents/{$document->id}/approve")->assertForbidden();
    }

    public function test_manager_approves_document_and_affiliate_is_notified(): void
    {
        $manager = $this->userWith('habilitation.manage');
        $document = HabilitationDocument::factory()->preValidated()->create();
        $this->actingAsApiUser($manager);

        $this->postJson("/api/admin/habilitation/documents/{$document->id}/approve", ['notes' => 'Todo en orden'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.reviewer.id', $manager->id);

        $this->assertDatabaseHas('habilitation_document_logs', [
            'habilitation_document_id' => $document->id,
            'action' => 'approved',
            'user_id' => $manager->id,
            'notes' => 'Todo en orden',
        ]);
        Mail::assertQueued(HabilitationDocumentReviewed::class, fn ($mail) => $mail->hasTo($document->email));
    }

    public function test_reject_requires_reason_and_notifies_affiliate(): void
    {
        $document = HabilitationDocument::factory()->preValidated()->create();
        $this->actingAsApiUser($this->userWith('habilitation.manage'));

        $this->postJson("/api/admin/habilitation/documents/{$document->id}/reject")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->postJson("/api/admin/habilitation/documents/{$document->id}/reject", ['reason' => 'El documento está ilegible.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'El documento está ilegible.');

        Mail::assertQueued(HabilitationDocumentReviewed::class);
    }

    public function test_cannot_review_a_document_that_was_already_approved(): void
    {
        $document = HabilitationDocument::factory()->approved()->create();
        $this->actingAsApiUser($this->userWith('habilitation.manage'));

        $this->postJson("/api/admin/habilitation/documents/{$document->id}/reject", ['reason' => 'Cambio de opinión'])
            ->assertStatus(409);
    }

    public function test_manager_corrects_data_and_document_is_revalidated(): void
    {
        HabilitationMinInsuredAmount::factory()->create(['process' => 'AUXILIAR', 'min_amount' => 400_000_000]);
        $document = HabilitationDocument::factory()->policy()->create([
            'status' => HabilitationDocumentStatus::NeedsReview,
            'document_number' => '1234567',
            'full_name' => 'MARIA PEREZ',
            'process' => 'AUXILIAR',
            'extracted_data' => ['insured_amount' => 100],
        ]);
        $this->actingAsApiUser($this->userWith('habilitation.manage'));

        $response = $this->putJson("/api/admin/habilitation/documents/{$document->id}", ['data' => [
            'insurer' => 'Aseguradora sin catálogo',
            'insured_name' => 'MARIA PEREZ',
            'insured_document' => '1234567',
            'insured_amount' => 500_000_000,
            'issued_at' => now()->subMonth()->toDateString(),
            'expires_at' => now()->addYear()->toDateString(),
            'unexpected' => 'ignored',
        ]]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'needs_review')
            ->assertJsonPath('data.data.insured_amount', 500_000_000)
            ->assertJsonPath('data.validation_issues.0.code', 'unknown_insurer');

        $this->assertArrayNotHasKey('unexpected', $document->refresh()->reviewed_data);
        $this->assertSame(['insured_amount' => 100], $document->extracted_data);
    }

    public function test_reprocess_dispatches_extraction_again(): void
    {
        Queue::fake();
        $document = HabilitationDocument::factory()->create(['status' => HabilitationDocumentStatus::NeedsReview]);
        $this->actingAsApiUser($this->userWith('habilitation.manage'));

        $this->postJson("/api/admin/habilitation/documents/{$document->id}/reprocess")->assertOk();

        Queue::assertPushed(ProcessHabilitationDocumentJob::class, fn ($job) => $job->documentId === $document->id);
    }

    public function test_show_includes_traceability_and_file_can_be_viewed(): void
    {
        Storage::fake('prosalud-private');
        $document = HabilitationDocument::factory()->preValidated()->create(['file_path' => 'habilitation/doc.pdf']);
        Storage::disk('prosalud-private')->put('habilitation/doc.pdf', '%PDF-1.4 fake');
        $document->logs()->create(['action' => 'uploaded', 'to_status' => 'received']);
        $this->actingAsApiUser($this->userWith('habilitation.view'));

        $this->getJson("/api/admin/habilitation/documents/{$document->id}")
            ->assertOk()
            ->assertJsonPath('data.logs.0.action', 'uploaded');

        $this->get("/api/admin/habilitation/documents/{$document->id}/file")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }
}
