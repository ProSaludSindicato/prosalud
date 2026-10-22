<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\HabilitationDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class HabilitationExcelExportTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        Storage::fake('prosalud-private');

        $this->manager = User::factory()->create();
        $this->manager->givePermissionTo('habilitation.manage');

        $plainToken = 'test-plain-'.Str::random(48);
        ApiToken::query()->create([
            'user_id' => $this->manager->id,
            'name' => 'phpunit',
            'token' => hash('sha256', $plainToken),
            'expires_at' => now()->addDay(),
        ]);
        $this->withCredentials()->withUnencryptedCookie('prosalud_auth_token', $plainToken);
    }

    public function test_export_includes_only_approved_documents_not_yet_exported(): void
    {
        $approved = HabilitationDocument::factory()->approved()->count(2)->create(['reviewed_by' => $this->manager->id]);
        HabilitationDocument::factory()->preValidated()->create();
        HabilitationDocument::factory()->approved()->create(['exported_at' => now()->subDay()]);

        $response = $this->postJson('/api/admin/habilitation/exports')
            ->assertCreated()
            ->assertJsonPath('data.documents_count', 2);

        $batchId = $response->json('data.id');
        foreach ($approved as $document) {
            $this->assertSame($batchId, $document->refresh()->export_batch_id);
            $this->assertNotNull($document->exported_at);
            $this->assertDatabaseHas('habilitation_document_logs', ['habilitation_document_id' => $document->id, 'action' => 'exported']);
        }

        $path = \App\Models\HabilitationExportBatch::query()->find($batchId)->path;
        Storage::disk('prosalud-private')->assertExists($path);

        $sheet = IOFactory::load(Storage::disk('prosalud-private')->path($path))->getActiveSheet();
        $this->assertSame('Número documento', $sheet->getCell('B1')->getValue());
        $this->assertSame(3, $sheet->getHighestRow());
        $this->assertSame('Código Fucsia', $sheet->getCell('F2')->getValue());

        $this->postJson('/api/admin/habilitation/exports')->assertUnprocessable();
    }

    public function test_export_batch_can_be_downloaded(): void
    {
        HabilitationDocument::factory()->approved()->create();
        $batchId = $this->postJson('/api/admin/habilitation/exports')->json('data.id');

        $this->get("/api/admin/habilitation/exports/{$batchId}/download")->assertOk()->assertDownload();
        $this->getJson('/api/admin/habilitation/exports')->assertOk()->assertJsonCount(1, 'data');
    }
}
