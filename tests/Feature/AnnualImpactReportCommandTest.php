<?php

namespace Tests\Feature;

use App\Constants\RequestStatuses;
use App\Constants\RequestTypes;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyQuestion;
use App\Models\AssemblyVote;
use App\Models\CertificadoConvenioRecord;
use App\Models\ChatbotConversation;
use App\Models\ConvenioEmailTracking;
use App\Models\HospitalRequest;
use App\Models\HospitalRequestTimeline;
use App\Models\RequestForm;
use App\Models\RequestResponse;
use App\Models\SstDeliveryItem;
use App\Models\SstDeliveryRecord;
use App\Models\User;
use App\Models\Vote;
use App\Models\WellnessDeliveryRequest;
use App\Models\WellnessEvent;
use App\Services\Metrics\AnnualImpact\Sections\ChatbotSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class AnnualImpactReportCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('prosalud-private');
    }

    public function test_it_exports_a_zip_with_metrics_from_every_module(): void
    {
        $this->seedActivity();

        $this->artisan('metrics:annual-impact', ['--from' => '2026-01-01', '--to' => '2026-03-31'])
            ->expectsOutputToContain('ZIP guardado en el disco prosalud-private')
            ->assertSuccessful();

        $files = $this->exportedFiles();
        $report = json_decode($files['metrics.json'], true);

        $this->assertSame([], $report['errors']);
        $this->assertSame(3, $report['requests']['total']);
        $this->assertSame(['2026-01' => 1, '2026-02' => 0, '2026-03' => 2], $report['requests']['by_month']);
        $this->assertEquals(24.0, $report['requests']['processing_time']['median_hours']);
        $this->assertSame(1, $report['requests']['responses']['total']);
        $this->assertSame(1, $report['certificates']['total']);

        $this->assertSame(1, $report['convenios']['totals']['generated']);
        $this->assertSame(1, $report['convenios']['totals']['signed_by_affiliate']);
        $this->assertSame(3, $report['convenios']['pages_signed_digitally']);
        $this->assertSame(1, $report['convenios']['signature_devices']['mobile']);
        $this->assertEquals(5.0, $report['convenios']['satisfaction']['average_score']);
        $this->assertSame(1, $report['convenios']['time_to_affiliate_signature_buckets']['de_1_a_24_horas']);

        $this->assertSame(1, $report['chatbot']['feedback']['like']);
        $this->assertSame(1, $report['chatbot']['feedback']['dislike']);
        $this->assertCount(1, $report['chatbot']['disliked_samples']);
        $this->assertSame(1, $report['elections']['total_votes']);

        $this->assertSame(4, $report['overview']['unique_affiliates']);
        $this->assertSame(1, $report['overview']['returning_affiliates']);
        $this->assertSame(1, $report['staff']['staff_with_activity']);

        $this->assertFalse($report['time_saved']['estimated']);
        $this->assertArrayNotHasKey('hours_saved', $report['time_saved']['totals']);
        $this->assertFalse($report['time_saved']['return_on_investment']['available']);
        $this->assertSame(8, $report['time_saved']['totals']['transactions']);
        $this->assertSame(46_000_000, $report['time_saved']['investment']['total_cop']);
        $this->assertSame(3, $report['time_saved']['investment']['months_in_operation']);
        $this->assertSame(5_750_000, $report['time_saved']['investment']['cost_per_transaction_cop']);
        $this->assertSame(11_500_000, $report['time_saved']['investment']['cost_per_affiliate_served_cop']);
        $this->assertSame(10_222, $report['time_saved']['investment']['cost_per_affiliate_in_base_per_month_cop']);
        $this->assertEquals(0.3, $report['overview']['affiliate_reach_percentage']);
        $this->assertStringNotContainsString('Horas de trabajo ahorradas', $files['headline_kpis.csv']);
        $this->assertStringContainsString('Costo por trámite o registro digital', $files['headline_kpis.csv']);
        $this->assertArrayNotHasKey('time_saved_estimate.csv', $files);
        $this->assertArrayHasKey('investment.csv', $files);

        $this->assertStringContainsString('Convenios firmados digitalmente', $files['headline_kpis.csv']);
        $this->assertStringContainsString('Certificados generados automáticamente', $files['headline_kpis.csv']);
        $this->assertStringContainsString('2026-03', $files['monthly_overview.csv']);
        $this->assertArrayHasKey('LEEME.txt', $files);
        $this->assertArrayHasKey('digital_transactions.csv', $files);
    }

    public function test_it_measures_assemblies_deliveries_inventory_and_wellness(): void
    {
        $staff = User::factory()->create();

        $assembly = Assembly::query()->forceCreate(['name' => 'Asamblea 2026', 'start_date' => '2026-04-18']);
        AssemblyAttendance::query()->forceCreate([
            'assembly_id' => $assembly->id,
            'document_number' => '2001',
            'is_delegate' => true,
            'signature_path' => 'assembly/firmas/2001.png',
            'authenticated_at' => '2026-04-18 08:00:00',
        ]);
        AssemblyQuestion::query()->forceCreate(['id' => (string) Str::uuid(), 'title' => '¿Aprueba el orden del día?', 'assembly_id' => $assembly->id]);
        AssemblyVote::query()->forceCreate([
            'id' => (string) Str::uuid(),
            'question_id' => AssemblyQuestion::query()->value('id'),
            'assembly_id' => $assembly->id,
            'voter_id' => '2001',
            'voter_name' => 'Delegado',
            'selected_options' => ['si'],
            'voted_at' => '2026-04-18 10:00:00',
        ]);

        $deliveryId = (string) Str::uuid();
        SstDeliveryRecord::query()->forceCreate([
            'id' => $deliveryId,
            'affiliate_id' => '2002',
            'affiliate_document_type' => 'CC',
            'affiliate_document_number' => '2002',
            'affiliate_hospital' => 'BELLO',
            'signed_document_type' => 'CC',
            'signed_document_number' => '2002',
            'delivered_by_user_id' => $staff->id,
            'delivered_by_name' => $staff->name,
            'delivered_at' => '2026-04-10 09:00:00',
            'signature_path' => 'sst/firmas/2002.png',
            'delivery_type' => 'first_time',
        ]);
        SstDeliveryItem::query()->forceCreate([
            'id' => (string) Str::uuid(),
            'delivery_id' => $deliveryId,
            'item_id' => 'pijama',
            'item_name' => 'Pijama quirúrgica',
            'item_category' => 'Dotación',
            'quantity' => 2,
        ]);

        $hospitalRequest = HospitalRequest::query()->forceCreate([
            'hospital_id' => 'h-1',
            'hospital_name' => 'Hospital Bello',
            'status' => 'delivered',
            'created_at' => '2026-04-01 08:00:00',
            'updated_at' => '2026-04-03 08:00:00',
        ]);
        HospitalRequestTimeline::query()->forceCreate([
            'hospital_request_id' => $hospitalRequest->id,
            'status' => 'delivered',
            'timestamp' => '2026-04-03 08:00:00',
        ]);

        WellnessEvent::query()->forceCreate([
            'title' => 'Día del médico',
            'date' => '2026-04-20',
            'category' => 'Celebración',
            'location' => 'Bello',
            'attendees' => 80,
        ]);
        WellnessDeliveryRequest::query()->forceCreate([
            'documento_afiliado' => '2003',
            'nombre_afiliado' => 'Afiliada',
            'beneficiarios' => [['nombre' => 'Hijo 1'], ['nombre' => 'Hijo 2']],
            'firma' => 'data:image/png;base64,AAA',
            'estado' => 'entregado',
            'entregado_por_user_id' => $staff->id,
            'created_at' => '2026-04-05 15:00:00',
            'updated_at' => '2026-04-05 15:00:00',
        ]);

        $this->artisan('metrics:annual-impact', ['--from' => '2026-04-01', '--to' => '2026-04-30'])->assertSuccessful();

        $report = json_decode($this->exportedFiles()['metrics.json'], true);

        $this->assertSame([], $report['errors']);
        $this->assertSame(1, $report['assemblies']['totals']['assemblies']);
        $this->assertSame(1, $report['assemblies']['assemblies'][0]['delegates']);
        $this->assertEquals(1.0, $report['assemblies']['assemblies'][0]['average_votes_per_question']);
        $this->assertEquals(2.0, $report['assemblies']['assemblies'][0]['session_hours']);
        $this->assertSame(2, $report['sst']['units_delivered']);
        $this->assertSame(1, $report['sst']['digital_signatures']);
        $this->assertSame(1, $report['inventory']['hospital_requests']);
        $this->assertEquals(48.0, $report['inventory']['hospital_request_lead_time']['median_hours']);
        $this->assertSame(80, $report['wellness']['gallery_events']['attendees']);
        $this->assertSame(2, $report['wellness_deliveries']['beneficiaries']);
        $this->assertSame([$staff->name => 1], $report['wellness_deliveries']['by_staff']);
        $this->assertSame(3, $report['overview']['unique_affiliates']);
        $this->assertSame(2, $report['staff']['ranking'][0]['total_actions']);
    }

    public function test_by_default_it_starts_at_the_launch_date_and_ignores_historical_records(): void
    {
        config(['annual_impact.launch_date' => '2025-11-01']);
        WellnessEvent::query()->forceCreate(['title' => 'Evento antiguo', 'date' => '2015-10-10', 'category' => 'Histórico', 'location' => 'Bello']);
        RequestForm::factory()->create(['created_at' => '2025-11-15 10:00:00']);

        $this->artisan('metrics:annual-impact', ['--to' => '2026-01-31'])->assertSuccessful();

        $report = json_decode($this->exportedFiles()['metrics.json'], true);

        $this->assertSame('2025-11-01', $report['metadata']['period']['from']);
        $this->assertSame(['2025-11', '2025-12', '2026-01'], array_keys($report['overview']['activity_by_month']));
        $this->assertSame(0, $report['wellness']['gallery_events']['total']);
        $this->assertSame(3, $report['time_saved']['investment']['months_in_operation']);
    }

    public function test_coverage_above_the_affiliate_base_is_explained_instead_of_shown_as_a_percentage(): void
    {
        $this->seedActivity();

        $this->artisan('metrics:annual-impact', ['--from' => '2026-01-01', '--to' => '2026-03-31', '--affiliate-base' => '2'])
            ->assertSuccessful();

        $kpis = $this->exportedFiles()['headline_kpis.csv'];

        $this->assertStringNotContainsString('Cobertura de la base de afiliados', $kpis);
        $this->assertStringContainsString('4 personas distintas usaron la plataforma, más que los ~2 afiliados actuales', $kpis);
    }

    public function test_test_agreements_are_excluded(): void
    {
        ConvenioEmailTracking::factory()->test()->create([
            'created_at' => '2026-02-01 09:00:00',
            'firmado_afiliado_at' => '2026-02-01 12:00:00',
        ]);

        $this->artisan('metrics:annual-impact', ['--from' => '2026-01-01', '--to' => '2026-03-31'])->assertSuccessful();

        $report = json_decode($this->exportedFiles()['metrics.json'], true);

        $this->assertSame(0, $report['convenios']['totals']['generated']);
        $this->assertSame(0, $report['convenios']['totals']['signed_by_affiliate']);
    }

    public function test_it_only_counts_records_inside_the_period(): void
    {
        $this->seedActivity();

        $this->artisan('metrics:annual-impact', ['--from' => '2026-03-01', '--to' => '2026-03-31'])->assertSuccessful();

        $report = json_decode($this->exportedFiles()['metrics.json'], true);

        $this->assertSame(2, $report['requests']['total']);
        $this->assertSame(['2026-03' => 2], $report['requests']['by_month']);
        $this->assertSame(0, $report['certificates']['total']);
        $this->assertSame(0, $report['convenios']['totals']['generated']);
    }

    public function test_it_succeeds_with_an_empty_database(): void
    {
        $this->artisan('metrics:annual-impact')->assertSuccessful();

        $report = json_decode($this->exportedFiles()['metrics.json'], true);

        $this->assertSame([], $report['errors']);
        $this->assertSame(0, $report['requests']['total']);
        $this->assertSame(0, $report['overview']['unique_affiliates']);
        $this->assertSame(0, $report['time_saved']['totals']['transactions']);
        $this->assertNull($report['time_saved']['investment']['cost_per_transaction_cop']);
    }

    public function test_it_adds_the_estimated_savings_scenario_only_when_requested(): void
    {
        $this->seedActivity();

        $this->artisan('metrics:annual-impact', [
            '--from' => '2026-01-01',
            '--to' => '2026-03-31',
            '--estimate-savings' => true,
            '--investment' => '1000000',
            '--hourly-cost' => '50000',
            '--affiliate-base' => '10',
        ])->assertSuccessful();

        $files = $this->exportedFiles();
        $report = json_decode($files['metrics.json'], true);
        $roi = $report['time_saved']['return_on_investment'];

        $this->assertTrue($report['time_saved']['estimated']);
        $this->assertGreaterThan(0, $report['time_saved']['totals']['hours_saved']);
        $this->assertSame(1_000_000, $roi['investment_total_cop']);
        $this->assertSame(1_000_000, $report['time_saved']['investment']['total_cop']);
        $this->assertEquals(50000, $roi['hourly_cost_cop']);
        $this->assertArrayHasKey('time_saved_estimate.csv', $files);
        $this->assertStringContainsString('Escenario estimado', $files['headline_kpis.csv']);
        $this->assertSame((int) round($report['time_saved']['totals']['hours_saved'] * 50000), $roi['value_generated_cop']);
        $this->assertEquals(40.0, $report['overview']['affiliate_reach_percentage']);
    }

    public function test_it_rejects_an_invalid_date(): void
    {
        $this->artisan('metrics:annual-impact', ['--from' => 'no-es-fecha'])
            ->expectsOutputToContain('Fecha inválida')
            ->assertFailed();

        $this->assertSame([], Storage::disk('prosalud-private')->allFiles());
    }

    public function test_it_rejects_a_start_date_after_the_end_date(): void
    {
        $this->artisan('metrics:annual-impact', ['--from' => '2026-05-01', '--to' => '2026-04-01'])
            ->expectsOutputToContain('posterior')
            ->assertFailed();
    }

    public function test_it_rejects_unknown_sections_and_invalid_amounts(): void
    {
        $this->artisan('metrics:annual-impact', ['--sections' => 'requests,habilitacion'])
            ->expectsOutputToContain('Secciones desconocidas: habilitacion')
            ->assertFailed();

        $this->artisan('metrics:annual-impact', ['--investment' => '-5'])
            ->expectsOutputToContain('--investment debe ser un número mayor que cero')
            ->assertFailed();
    }

    public function test_it_limits_module_sections_when_requested(): void
    {
        $this->seedActivity();

        $this->artisan('metrics:annual-impact', ['--sections' => 'requests', '--from' => '2026-01-01', '--to' => '2026-03-31'])
            ->assertSuccessful();

        $report = json_decode($this->exportedFiles()['metrics.json'], true);

        $this->assertSame(3, $report['requests']['total']);
        $this->assertArrayNotHasKey('convenios', $report);
        $this->assertArrayHasKey('executive_value', $report);
    }

    public function test_a_failing_section_is_reported_and_the_rest_is_exported(): void
    {
        $this->seedActivity();
        $this->app->bind(ChatbotSection::class, fn (): ChatbotSection => new class extends ChatbotSection
        {
            protected function build(array $results): array
            {
                throw new RuntimeException('chatbot caído');
            }
        });

        $this->artisan('metrics:annual-impact', ['--from' => '2026-01-01', '--to' => '2026-03-31'])
            ->expectsOutputToContain('chatbot: chatbot caído')
            ->assertSuccessful();

        $report = json_decode($this->exportedFiles()['metrics.json'], true);

        $this->assertSame([['section' => 'chatbot', 'error' => 'chatbot caído']], $report['errors']);
        $this->assertFalse($report['chatbot']['available']);
        $this->assertSame(3, $report['requests']['total']);
    }

    private function seedActivity(): void
    {
        $staff = User::factory()->create();

        $completed = RequestForm::factory()->create([
            'document_number' => '1001',
            'status' => RequestStatuses::COMPLETED,
            'created_at' => '2026-01-10 09:00:00',
            'processed_at' => '2026-01-11 09:00:00',
        ]);
        RequestForm::factory()->create([
            'document_number' => '1001',
            'request_type' => RequestTypes::COMPENSACION_ANUAL,
            'status' => RequestStatuses::REJECTED,
            'rejection_reason' => 'Documentos incompletos',
            'created_at' => '2026-03-07 22:00:00',
            'processed_at' => '2026-03-08 22:00:00',
        ]);
        RequestForm::factory()->create([
            'document_number' => '1002',
            'created_at' => '2026-03-05 10:00:00',
        ]);
        RequestResponse::query()->create([
            'request_form_id' => $completed->id,
            'responded_by' => $staff->id,
            'status' => RequestStatuses::COMPLETED,
            'email_subject' => 'Respuesta',
            'email_body' => 'Listo',
            'created_at' => '2026-01-11 09:00:00',
        ]);

        CertificadoConvenioRecord::query()->create([
            'document_number' => '1003',
            'consecutivo' => '20260115-001',
            'storage_path' => 'certificados/convenio/1003.pdf',
            'generated_at' => '2026-01-15 20:00:00',
        ]);

        ConvenioEmailTracking::factory()->create([
            'documento' => '1004',
            'estado' => 'enviado',
            'signing_estado' => ConvenioEmailTracking::SIGNING_FIRMADO_AFILIADO,
            'created_at' => '2026-02-02 09:00:00',
            'enviado_at' => '2026-02-02 09:00:00',
            'firmado_afiliado_at' => '2026-02-02 12:00:00',
            'pdf_original_page_count' => 3,
            'signed_user_agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)',
            'signing_satisfaction_score' => 5,
            'generated_by_user_id' => $staff->id,
        ]);

        foreach ([['¿Cómo pido un certificado?', 'like', '2026-03-01 10:00:00'], ['¿Cuándo pagan?', 'dislike', '2026-03-01 10:05:00']] as [$question, $feedback, $date]) {
            $conversation = new ChatbotConversation([
                'conversation_id' => 'c1',
                'user_question' => $question,
                'bot_answer' => 'Respuesta del bot',
                'feedback' => $feedback,
            ]);
            $conversation->created_at = $date;
            $conversation->updated_at = $date;
            $conversation->save();
        }

        Vote::query()->create([
            'voter_document_type' => 'CC',
            'voter_document_number' => '1002',
            'voter_full_name' => 'Afiliado Votante',
            'voter_hospital' => 'BELLO',
            'candidate_id' => 'cand-1',
            'candidate_name' => 'Candidato',
            'candidate_position' => 'Delegado',
            'candidate_hospital' => 'BELLO',
            'voter_position' => 'Médico',
            'candidate_election_key' => '2026-1',
            'vote_timestamp' => '2026-03-10 11:00:00',
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function exportedFiles(): array
    {
        $paths = Storage::disk('prosalud-private')->allFiles('reports/annual-impact');
        $this->assertCount(1, $paths);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('prosalud-private')->path($paths[0])));

        $files = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            $files[$name] = (string) $zip->getFromName($name);
        }
        $zip->close();

        return $files;
    }
}
