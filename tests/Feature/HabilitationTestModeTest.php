<?php

namespace Tests\Feature;

use App\Mail\HabilitationDocumentReceived;
use App\Models\ApiToken;
use App\Models\HabilitationDocument;
use App\Models\HabilitationExpiration;
use App\Models\User;
use App\Services\Habilitation\HabilitationAffiliateProfileService;
use App\Services\Habilitation\HabilitationReminderService;
use App\Services\VoterSessionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class HabilitationTestModeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('prosalud-private');
        Mail::fake();
        Queue::fake();
        config(['habilitation.test_mode' => true]);

        $this->mock(HabilitationAffiliateProfileService::class)
            ->shouldReceive('resolve')
            ->andReturn([
                'full_name' => 'MARIA PEREZ GOMEZ',
                'email' => 'maria.perez@example.com',
                'process' => 'AUXILIAR DE ENFERMERIA',
                'hospital' => 'HMFS - BELLO',
            ]);
    }

    private function affiliateToken(): string
    {
        $sessions = app(VoterSessionService::class);

        return $sessions->issue('CC', '1234567', '', $sessions->affiliateDataUpdateScope());
    }

    private function signInInternalUser(string $email = 'talento.humano@prosalud.test'): void
    {
        $user = User::factory()->create(['email' => $email]);
        $plainToken = 'test-plain-'.Str::random(48);
        ApiToken::query()->create(['user_id' => $user->id, 'name' => 'phpunit', 'token' => hash('sha256', $plainToken), 'expires_at' => now()->addDay()]);
        $this->withCredentials()->withUnencryptedCookie('prosalud_auth_token', $plainToken);
    }

    private function upload(): \Illuminate\Testing\TestResponse
    {
        return $this->withHeader(VoterSessionService::HEADER, $this->affiliateToken())
            ->post('/api/habilitation/documents', [
                'kind' => 'course',
                'files' => [UploadedFile::fake()->create('codigo-fucsia.pdf', 300, 'application/pdf')],
            ], ['Accept' => 'application/json']);
    }

    public function test_availability_reports_test_mode_and_access(): void
    {
        $this->getJson('/api/habilitation/availability')
            ->assertOk()
            ->assertJsonPath('data.test_mode', true)
            ->assertJsonPath('data.available', false);

        $this->signInInternalUser();

        $this->getJson('/api/habilitation/availability')->assertJsonPath('data.available', true);
    }

    public function test_availability_is_open_outside_test_mode(): void
    {
        config(['habilitation.test_mode' => false]);

        $this->getJson('/api/habilitation/availability')
            ->assertJsonPath('data.test_mode', false)
            ->assertJsonPath('data.available', true);
    }

    public function test_affiliate_without_internal_session_cannot_use_the_service(): void
    {
        $this->upload()->assertForbidden()->assertJsonPath('error_code', 'HABILITATION_NOT_AVAILABLE');

        $this->withHeader(VoterSessionService::HEADER, $this->affiliateToken())
            ->getJson('/api/habilitation/me')
            ->assertForbidden();

        $this->assertDatabaseCount('habilitation_documents', 0);
        Mail::assertNothingQueued();
    }

    public function test_emails_go_to_the_internal_user_instead_of_the_affiliate(): void
    {
        $this->signInInternalUser('talento.humano@prosalud.test');

        $this->upload()->assertCreated();

        $this->assertSame('talento.humano@prosalud.test', HabilitationDocument::query()->value('email'));
        Mail::assertQueued(HabilitationDocumentReceived::class, fn ($mail) => $mail->hasTo('talento.humano@prosalud.test'));
        Mail::assertNotQueued(HabilitationDocumentReceived::class, fn ($mail) => $mail->hasTo('maria.perez@example.com'));
    }

    public function test_me_shows_the_internal_test_recipient(): void
    {
        $this->signInInternalUser('talento.humano@prosalud.test');

        $this->withHeader(VoterSessionService::HEADER, $this->affiliateToken())
            ->getJson('/api/habilitation/me')
            ->assertOk()
            ->assertJsonPath('data.email_masked', 'talento.humano@prosalud.test')
            ->assertJsonPath('data.test_mode', true);
    }

    public function test_affiliate_reminders_are_not_sent_in_test_mode(): void
    {
        $today = Carbon::parse('2026-11-21');
        HabilitationExpiration::factory()->create(['email' => 'maria.perez@example.com', 'expires_at' => $today->copy()->addDays(30)]);

        $result = app(HabilitationReminderService::class)->sendDueReminders($today);

        $this->assertSame(0, $result['sent']);
        Mail::assertNothingSent();

        $this->artisan('habilitation:send-reminders')
            ->expectsOutputToContain('Modo de prueba activo')
            ->assertSuccessful();
    }
}
