<?php

namespace Tests\Feature;

use App\Mail\HabilitationDocumentReceived;
use App\Mail\HabilitationDocumentReviewed;
use App\Mail\HabilitationExpirationReminder;
use App\Mail\HabilitationWeeklyDigest;
use App\Models\HabilitationDocument;
use App\Models\HabilitationExpiration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HabilitationMailablesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.frontend.url' => 'https://prosalud.test', 'habilitation.upload_path' => '/servicios/documentos-habilitacion']);
    }

    public function test_received_mail_renders_reference(): void
    {
        $document = HabilitationDocument::factory()->create(['full_name' => 'MARIA PEREZ']);

        $html = (new HabilitationDocumentReceived($document))->render();

        $this->assertStringContainsString('MARIA PEREZ', $html);
        $this->assertStringContainsString('HAB-'.str_pad((string) $document->id, 6, '0', STR_PAD_LEFT), $html);
    }

    public function test_rejected_mail_renders_reason_and_upload_link(): void
    {
        $document = HabilitationDocument::factory()->create(['status' => 'rejected', 'rejection_reason' => 'Documento ilegible']);

        $mail = new HabilitationDocumentReviewed($document);
        $html = $mail->render();

        $mail->assertHasSubject('Tu documento de habilitación fue rechazado - ProSalud');
        $this->assertStringContainsString('Documento ilegible', $html);
        $this->assertStringContainsString('https://prosalud.test/servicios/documentos-habilitacion', $html);
    }

    public function test_approved_mail_renders_without_upload_link(): void
    {
        $document = HabilitationDocument::factory()->approved()->create();

        $html = (new HabilitationDocumentReviewed($document))->render();

        $this->assertStringContainsString('aprobado', $html);
        $this->assertStringNotContainsString('Cargar documento', $html);
    }

    public function test_reminder_mail_renders_days_left(): void
    {
        $expiration = HabilitationExpiration::factory()->create(['item_name' => 'Código Fucsia', 'expires_at' => today()->addDays(7)]);

        $mail = new HabilitationExpirationReminder($expiration, 7);

        $mail->assertHasSubject('Tu Curso Código Fucsia vence en 7 días - ProSalud');
        $this->assertStringContainsString('7 días', $mail->render());
    }

    public function test_weekly_digest_renders_summary_and_attachment(): void
    {
        $mail = new HabilitationWeeklyDigest(['expired' => 3, 'upcoming' => 5, 'pending_review' => 2, 'pending_export' => 1], 'PKfake', 'vencimientos.xlsx');

        $mail->assertHasAttachedData('PKfake', 'vencimientos.xlsx', ['mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
        $this->assertStringContainsString('Vencen en los próximos 30 días', $mail->render());
    }
}
