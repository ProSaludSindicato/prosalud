<?php

namespace Tests\Feature;

use App\Enums\HabilitationDocumentKind;
use App\Enums\HabilitationDocumentStatus;
use App\Mail\HabilitationMissingRequirementsReminder;
use App\Models\ApiToken;
use App\Models\HabilitationAffiliateSnapshot;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationDocument;
use App\Models\HabilitationExpiration;
use App\Models\User;
use App\Services\Habilitation\HabilitationCatalogService;
use App\Services\Habilitation\HabilitationComplianceService;
use App\Services\VoterSessionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class HabilitationComplianceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 08:00:00');
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $this->seed(\Database\Seeders\HabilitationCatalogSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function course(int $prosanetId): HabilitationCourseType
    {
        return HabilitationCourseType::query()->where('prosanet_id', $prosanetId)->firstOrFail();
    }

    private function expiration(HabilitationAffiliateSnapshot $snapshot, int $prosanetId, string $expiresAt, bool $hasExpiration = true): void
    {
        $course = $this->course($prosanetId);
        HabilitationExpiration::factory()->create([
            'document_number' => $snapshot->document_number,
            'kind' => HabilitationDocumentKind::Course,
            'habilitation_course_type_id' => $course->id,
            'item_name' => $course->name,
            'expires_at' => $expiresAt,
            'has_registered_expiration' => $hasExpiration,
        ]);
    }

    public function test_hospital_and_profile_are_resolved_from_real_prosanet_names(): void
    {
        $catalog = app(HabilitationCatalogService::class);

        $this->assertSame('LA MARIA', $catalog->matchHospital('HLM - GRUPO 1')?->name);
        $this->assertSame('LA MARIA', $catalog->matchHospital('LAMARIAVIH037')?->name);
        $this->assertSame('HMFS BELLO', $catalog->matchHospital('HMFS - BELLO')?->name);
        $this->assertSame('RIONEGRO', $catalog->matchHospital('HSJDRionegro')?->name);
        $this->assertNull($catalog->matchHospital('VENANCIO'));

        $this->assertSame('AUXILIARES ENFEMRERIA Y LABORATIRO', $catalog->resolveProfile('HMFS - BELLO', 'AUXILIAR DE ENFERMERIA - URGENCIAS')?->name);
        $this->assertSame('JEFES', $catalog->resolveProfile('HMFS - BELLO', 'ENFERMERO(A) PROFESIONAL - UCI')?->name);
        $this->assertSame('MEDICOS', $catalog->resolveProfile('HSJDRionegro', 'MEDICO(A) GENERAL - URGENCIAS')?->name);
        $this->assertSame('AUXILIARES - PISO', $catalog->resolveProfile('HLM - GRUPO 1', 'AUXILIAR DE ENFERMERIA')?->name);
        $this->assertNull($catalog->resolveProfile('HMFS - BELLO', 'GESTOR'));
    }

    public function test_course_suggested_by_ai_is_checked_against_the_certificate_name(): void
    {
        $catalog = app(HabilitationCatalogService::class);

        $this->assertSame(24, $catalog->resolveCourse(27, 'Curso de Integridad, Transparencia y Lucha Contra la Corrupción')?->prosanet_id);
        $this->assertSame(12, $catalog->resolveCourse(31, 'Curso de Acompañamiento en Proceso de Duelo con Énfasis en Terapia Emocional')?->prosanet_id);
        $this->assertSame(6, $catalog->resolveCourse(6, 'Seguridad del paciente en la administración de medicamentos')?->prosanet_id);
        $this->assertSame(23, $catalog->resolveCourse(23, 'Curso de bioseguridad')?->prosanet_id);
        $this->assertSame(27, $catalog->resolveCourse(null, 'Seguridad Clínica del Paciente y Calidad Asistencial')?->prosanet_id);
        $this->assertNull($catalog->resolveCourse(null, 'Curso de manejo de residuos'));
        $this->assertSame(48, $catalog->resolveCourse(47, 'Brote de Sarampión en la Era de Poseliminación: Estudio de Caso')?->prosanet_id);
    }

    public function test_hospital_specific_course_variant_follows_the_affiliate_profile(): void
    {
        $catalog = app(HabilitationCatalogService::class);
        $auxiliary = $catalog->resolveProfile('HMFS - BELLO', 'AUXILIAR DE ENFERMERIA - CIRUGIA');
        $doctor = $catalog->resolveProfile('HMFS - BELLO', 'MEDICO(A) GENERAL - URGENCIAS');

        $this->assertSame(28, $catalog->resolveCourse(50, 'Curso de Emergencias en Ginecobstetricia - Código Rojo', $auxiliary)?->prosanet_id);
        $this->assertSame(28, $catalog->resolveCourse(50, 'Curso de Emergencias en Ginecobstetricia - Código Rojo', $doctor)?->prosanet_id);
        $this->assertSame(50, $catalog->resolveCourse(28, 'Código Rojo - HMFS', $doctor)?->prosanet_id);
        $this->assertSame(28, $catalog->resolveCourse(50, 'Código Rojo', null)?->prosanet_id);
    }

    public function test_extracted_course_is_resolved_with_the_affiliate_profile_and_keeps_the_suggestion(): void
    {
        $document = HabilitationDocument::factory()->create(['hospital' => 'HMFS - BELLO', 'process' => 'AUXILIAR DE ENFERMERIA - CIRUGIA']);

        $data = app(\App\Services\Habilitation\HabilitationValidationService::class)
            ->resolveExtractedCourse($document, ['course_prosanet_id' => 50, 'course_name' => 'Código Rojo']);

        $this->assertSame(28, $data['course_prosanet_id']);
        $this->assertSame(50, $data['course_prosanet_id_suggested']);
    }

    public function test_min_insured_amount_uses_the_most_specific_process(): void
    {
        $catalog = app(HabilitationCatalogService::class);

        $this->assertSame(400_000_000, $catalog->minInsuredAmountFor('AUXILIAR DE ENFERMERIA - URGENCIAS'));
        $this->assertSame(600_000_000, $catalog->minInsuredAmountFor('ENFERMERO(A) PROFESIONAL - TRIAGE'));
        $this->assertSame(700_000_000, $catalog->minInsuredAmountFor('MEDICO(A) GENERAL - URGENCIAS'));
        $this->assertSame(600_000_000, $catalog->minInsuredAmountFor('JEFE DE ENFERMERIA - UCI'));
        $this->assertNull($catalog->minInsuredAmountFor('GESTOR'));
    }

    public function test_compliance_classifies_each_required_course(): void
    {
        $snapshot = HabilitationAffiliateSnapshot::factory()->create(['hospital' => 'HLM - GRUPO 1', 'process' => 'APH']);
        $this->expiration($snapshot, 1, '2027-06-01');
        $this->expiration($snapshot, 4, '2026-12-01');
        $this->expiration($snapshot, 12, '2026-01-10');
        $this->expiration($snapshot, 14, '2025-05-05', hasExpiration: false);
        HabilitationDocument::factory()->approved()->create([
            'document_number' => $snapshot->document_number,
            'extracted_data' => ['course_prosanet_id' => 12, 'issued_at' => '2026-11-01', 'expires_at' => '2028-11-01'],
        ]);

        $compliance = app(HabilitationComplianceService::class)->forSnapshot($snapshot->fresh());
        $statuses = collect($compliance['items'])->pluck('status', 'course_prosanet_id');

        $this->assertSame('APH', $compliance['profile']['name']);
        $this->assertSame('valid', $statuses[1]);
        $this->assertSame('expiring', $statuses[4]);
        $this->assertSame('valid', $statuses[12]);
        $this->assertSame('platform', collect($compliance['items'])->firstWhere('course_prosanet_id', 12)['source']);
        $this->assertSame('no_expiration_registered', $statuses[14]);
        $this->assertSame('missing', $statuses[46]);
        $this->assertSame($compliance['required'] - $compliance['compliant'], $compliance['pending']);
    }

    public function test_affiliate_checklist_links_uploaded_documents_to_each_requirement(): void
    {
        $affiliate = ['document_number' => '7654321', 'hospital' => 'HLM - GRUPO 1', 'process' => 'APH'];
        $inReview = HabilitationDocument::factory()->preValidated(['course_prosanet_id' => 4, 'expires_at' => '2027-11-01'])->create($affiliate);
        $approved = HabilitationDocument::factory()->approved()->create([
            ...$affiliate,
            'extracted_data' => ['course_prosanet_id' => 12, 'issued_at' => '2026-11-01', 'expires_at' => '2028-11-01'],
        ]);
        $rejected = HabilitationDocument::factory()->preValidated(['course_prosanet_id' => 1])->create([...$affiliate, 'status' => HabilitationDocumentStatus::Rejected]);
        $notRequired = HabilitationDocument::factory()->preValidated(['course_prosanet_id' => 999])->create($affiliate);

        $documents = HabilitationDocument::query()->where('document_number', '7654321')->get();
        $checklist = app(HabilitationComplianceService::class)->checklistFor('7654321', $documents);
        $items = collect($checklist['items'])->keyBy('course_prosanet_id');

        $this->assertSame('APH', $checklist['profile']['name']);
        $this->assertSame('missing', $items[4]['status']);
        $this->assertSame($inReview->id, $items[4]['document_id']);
        $this->assertSame('pre_validated', $items[4]['document_status']);
        $this->assertSame('valid', $items[12]['status']);
        $this->assertSame($approved->id, $items[12]['document_id']);
        $this->assertNull($items[1]['document_id']);
        $this->assertNull($items[46]['document_id']);
        $this->assertSame(1, $checklist['in_review']);
        $this->assertSame($checklist['pending'] - 1, $checklist['missing']);
        $this->assertEqualsCanonicalizing([$rejected->id, $notRequired->id], $checklist['extra_document_ids']);
    }

    public function test_admin_sees_the_affiliate_file_with_checklist(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo('habilitation.view');
        $plainToken = 'test-plain-'.Str::random(48);
        ApiToken::query()->create(['user_id' => $user->id, 'name' => 'phpunit', 'token' => hash('sha256', $plainToken), 'expires_at' => now()->addDay()]);
        $this->withCredentials()->withUnencryptedCookie('prosalud_auth_token', $plainToken);

        HabilitationDocument::factory()->preValidated()->count(2)->create(['document_number' => '7654321', 'hospital' => 'HLM - GRUPO 1', 'process' => 'APH']);

        $this->getJson('/api/admin/habilitation/affiliates/7654321')
            ->assertOk()
            ->assertJsonPath('data.checklist.profile.name', 'APH')
            ->assertJsonCount(2, 'data.documents')
            ->assertJsonPath('data.checklist.in_review', 1);

        $this->getJson('/api/admin/habilitation/document-groups')
            ->assertOk()
            ->assertJsonPath('data.0.checklist.profile.name', 'APH')
            ->assertJsonPath('data.0.checklist.in_review', 1);

        $this->getJson('/api/admin/habilitation/affiliates/0000')->assertNotFound();
    }

    public function test_affiliate_without_matching_profile_is_unmapped(): void
    {
        $snapshot = HabilitationAffiliateSnapshot::factory()->create(['hospital' => 'VENANCIO', 'process' => 'GESTOR']);

        $compliance = app(HabilitationComplianceService::class)->forSnapshot($snapshot);

        $this->assertNull($compliance['profile']);
        $this->assertSame([], $compliance['items']);
    }

    public function test_admin_lists_compliance_filtered_by_status(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo('habilitation.view');
        $plainToken = 'test-plain-'.Str::random(48);
        ApiToken::query()->create(['user_id' => $user->id, 'name' => 'phpunit', 'token' => hash('sha256', $plainToken), 'expires_at' => now()->addDay()]);
        $this->withCredentials()->withUnencryptedCookie('prosalud_auth_token', $plainToken);

        HabilitationAffiliateSnapshot::factory()->create(['full_name' => 'CON PENDIENTES', 'hospital' => 'HMFS - BELLO', 'process' => 'AUXILIAR DE ENFERMERIA']);
        HabilitationAffiliateSnapshot::factory()->create(['full_name' => 'SIN PERFIL', 'hospital' => 'VENANCIO', 'process' => 'GESTOR']);
        HabilitationAffiliateSnapshot::factory()->create(['full_name' => 'CONTADOR SINDICATO', 'hospital' => 'ADMON', 'process' => 'CONTADOR(A)']);
        HabilitationAffiliateSnapshot::factory()->withoutActiveAgreement()->create(['full_name' => 'RETIRADO']);

        $this->getJson('/api/admin/habilitation/compliance?status=pending')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.full_name', 'CON PENDIENTES')
            ->assertJsonPath('summary.unmapped', 1)
            ->assertJsonPath('summary.union_staff', 1);

        $this->getJson('/api/admin/habilitation/compliance?status=unmapped')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.full_name', 'SIN PERFIL')
            ->assertJsonPath('data.0.group', 'unmapped_hospital');

        $this->getJson('/api/admin/habilitation/compliance?status=union_staff')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.full_name', 'CONTADOR SINDICATO');

        $this->getJson('/api/admin/habilitation/compliance')
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function test_affiliate_sees_their_requirements(): void
    {
        $snapshot = HabilitationAffiliateSnapshot::factory()->create(['hospital' => 'HSJDRionegro', 'process' => 'CAMILLERO']);
        $sessions = app(VoterSessionService::class);
        $token = $sessions->issue('CC', $snapshot->document_number, '', $sessions->affiliateDataUpdateScope());

        $this->withHeader(VoterSessionService::HEADER, $token)
            ->getJson('/api/habilitation/my-requirements')
            ->assertOk()
            ->assertJsonPath('data.profile.name', 'CAMILLERO')
            ->assertJsonPath('data.items.0.status', 'missing');
    }

    public function test_monthly_missing_reminder_is_disabled_by_default(): void
    {
        Mail::fake();
        HabilitationAffiliateSnapshot::factory()->create(['email' => 'afiliado@example.com', 'hospital' => 'HSJDRionegro', 'process' => 'CONDUCTOR']);

        $this->artisan('habilitation:send-missing-reminders')->expectsOutputToContain('deshabilitado')->assertSuccessful();
        $this->artisan('habilitation:send-missing-reminders', ['--dry-run' => true])->expectsOutputToContain('[Simulación] Recordatorios de faltantes enviados: 1')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_monthly_missing_reminder_is_sent_once_per_month(): void
    {
        Mail::fake();
        config(['habilitation.missing_reminders_enabled' => true]);
        $snapshot = HabilitationAffiliateSnapshot::factory()->create(['email' => 'afiliado@example.com', 'hospital' => 'HSJDRionegro', 'process' => 'CONDUCTOR']);
        HabilitationAffiliateSnapshot::factory()->create(['email' => 'otro@example.com', 'hospital' => 'VENANCIO', 'process' => 'GESTOR']);

        $this->artisan('habilitation:send-missing-reminders')->assertSuccessful();
        $this->artisan('habilitation:send-missing-reminders')->assertSuccessful();

        Mail::assertSent(HabilitationMissingRequirementsReminder::class, 1);
        Mail::assertSent(HabilitationMissingRequirementsReminder::class, fn ($mail) => $mail->hasTo('afiliado@example.com') && count($mail->items) === 5);
        $this->assertDatabaseHas('habilitation_reminder_logs', ['stage' => 'missing_monthly', 'recipient' => $snapshot->email, 'status' => 'sent']);

        $html = (new HabilitationMissingRequirementsReminder($snapshot, [['course_prosanet_id' => 21, 'course_name' => 'PRIMEROS AUXILIOS', 'status' => 'missing', 'expires_at' => null, 'source' => null]]))->render();
        $this->assertStringContainsString('Sin registrar', $html);
    }
}
