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

    public function test_export_uses_the_prosanet_import_format(): void
    {
        $this->seed(\Database\Seeders\HabilitationCatalogSeeder::class);
        $course = HabilitationDocument::factory()->approved()->create([
            'document_number' => '1036456789',
            'reviewed_by' => $this->manager->id,
            'extracted_data' => ['course_prosanet_id' => 4, 'issued_at' => '2026-08-21', 'expires_at' => '2028-08-21'],
        ]);
        HabilitationDocument::factory()->approved()->create([
            'document_number' => '43657157',
            'reviewed_at' => now()->addMinute(),
            'extracted_data' => ['course_prosanet_id' => 14, 'issued_at' => '2026-08-19', 'expires_at' => null],
        ]);
        HabilitationDocument::factory()->policy()->approved()->create([
            'document_number' => '21466364',
            'reviewed_at' => now()->addMinutes(2),
            'extracted_data' => ['insurer' => 'SURA', 'insured_amount' => 600_000_000, 'valid_from' => '2026-10-04', 'valid_until' => '2027-10-03'],
        ]);
        HabilitationDocument::factory()->preValidated()->create();
        HabilitationDocument::factory()->approved()->create(['exported_at' => now()->subDay()]);

        $response = $this->postJson('/api/admin/habilitation/exports')
            ->assertCreated()
            ->assertJsonPath('data.documents_count', 3);

        $batch = \App\Models\HabilitationExportBatch::query()->find($response->json('data.id'));
        $this->assertSame($batch->id, $course->refresh()->export_batch_id);
        $this->assertDatabaseHas('habilitation_document_logs', ['habilitation_document_id' => $course->id, 'action' => 'exported']);

        $workbook = IOFactory::load(Storage::disk('prosalud-private')->path($batch->path));
        $this->assertNotNull($workbook->getSheetByName('Cursos'));
        $rows = $workbook->getSheetByName('Datos')->toArray();

        $this->assertSame(['Documento afiliado', 'Curso', 'Fecha expedicion', 'Fecha vencimiento'], array_map('trim', $rows[0]));
        $this->assertSame(['1036456789', '4:CODIGO FUCSIA (ATENCION A VICTIMAS DE VIOLENCIA SEXUAL)', '21/08/2026', '21/08/2028'], $rows[1]);
        $this->assertSame(['43657157', '14:ATENCION INTEGRAL EN SALUD  A VICTIMAS DE ATAQUES CON ACIDOS O AGENTES QUIMICOS', '19/08/2026', '19/08/2026'], $rows[2]);
        $this->assertSame(['21466364', '46:POLIZA DE RESPONSABILIDAD CIVIL', '04/10/2026', '03/10/2027'], $rows[3]);
        $this->assertCount(4, $rows);

        $this->postJson('/api/admin/habilitation/exports')->assertUnprocessable();
    }

    public function test_course_without_catalog_course_cannot_be_approved(): void
    {
        $document = HabilitationDocument::factory()->preValidated(['course_name' => 'Curso desconocido', 'issued_at' => '2026-01-01'])->create();

        $this->postJson("/api/admin/habilitation/documents/{$document->id}/approve")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Selecciona el curso del catálogo de ProSanet antes de aprobar; es necesario para la exportación.');
    }

    public function test_export_batch_can_be_downloaded(): void
    {
        HabilitationDocument::factory()->approved()->create();
        $batchId = $this->postJson('/api/admin/habilitation/exports')->json('data.id');

        $this->get("/api/admin/habilitation/exports/{$batchId}/download")->assertOk()->assertDownload();
        $this->getJson('/api/admin/habilitation/exports')->assertOk()->assertJsonCount(1, 'data');
    }
}
