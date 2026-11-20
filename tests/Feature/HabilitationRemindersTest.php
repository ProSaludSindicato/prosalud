<?php

namespace Tests\Feature;

use App\Enums\HabilitationDocumentKind;
use App\Mail\HabilitationExpirationReminder;
use App\Mail\HabilitationWeeklyDigest;
use App\Models\HabilitationDocument;
use App\Models\HabilitationExpiration;
use App\Models\HabilitationReminderLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class HabilitationRemindersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-22 08:00:00');
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_sync_imports_affiliates_and_courses_and_removes_stale_records(): void
    {
        $this->seed(\Database\Seeders\HabilitationCatalogSeeder::class);
        $path = storage_path('framework/testing/habilitation_mock.json');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode([
            ['document_number' => '1', 'full_name' => 'UNO', 'email' => 'uno@example.com', 'hospital' => 'HMFS - BELLO', 'process' => 'AUXILIAR DE ENFERMERIA - URGENCIAS', 'items' => [
                ['kind' => 'course', 'item_name' => 'CODIGO FUCSIA (ATENCION A VICTIMAS DE VIOLENCIA SEXUAL)', 'issued_in_days' => -700, 'expires_in_days' => 15],
                ['kind' => 'course', 'item_name' => 'GESTION DEL DUELO', 'issued_in_days' => -10, 'expires_in_days' => -10],
            ]],
            ['document_number' => '2', 'full_name' => 'DOS', 'email' => 'dos@example.com', 'hospital' => 'VENANCIO', 'process' => 'GESTOR', 'items' => []],
        ]));
        config(['habilitation.expiration_source' => 'mock', 'habilitation.mock_expirations_path' => $path]);
        HabilitationExpiration::factory()->create(['document_number' => '99', 'synced_at' => now()->subDay()]);

        $this->artisan('habilitation:sync-expirations')
            ->expectsOutputToContain('Afiliados sincronizados: 2. Vencimientos: 2. Eliminados: 1.')
            ->assertSuccessful();

        $this->assertDatabaseHas('habilitation_affiliate_snapshots', ['document_number' => '1', 'hospital' => 'HMFS - BELLO']);
        $this->assertDatabaseHas('habilitation_affiliate_snapshots', ['document_number' => '2']);
        $fucsia = HabilitationExpiration::query()->where('item_name', 'like', 'CODIGO FUCSIA%')->first();
        $this->assertSame('2026-11-06', $fucsia->expires_at->toDateString());
        $this->assertSame(4, $fucsia->courseType->prosanet_id);
        $this->assertTrue($fucsia->has_registered_expiration);
        $this->assertFalse(HabilitationExpiration::query()->where('item_name', 'GESTION DEL DUELO')->first()->has_registered_expiration);
        $this->assertDatabaseMissing('habilitation_expirations', ['document_number' => '99']);

        File::delete($path);
    }

    public function test_courses_without_registered_expiration_do_not_trigger_reminders(): void
    {
        HabilitationExpiration::factory()->create(['expires_at' => today()->addDays(7)->toDateString(), 'has_registered_expiration' => false]);

        $this->artisan('habilitation:send-reminders')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_reminders_are_sent_only_on_configured_stages(): void
    {
        foreach ([30, 15, 7, 1, 0, 20, 45, -1] as $days) {
            HabilitationExpiration::factory()->create(['expires_at' => today()->addDays($days)->toDateString(), 'item_name' => "Curso {$days}"]);
        }

        $this->artisan('habilitation:send-reminders')->assertSuccessful();

        Mail::assertSent(HabilitationExpirationReminder::class, 5);
        $this->assertEqualsCanonicalizing(
            ['30', '15', '7', '1', '0'],
            HabilitationReminderLog::query()->where('status', 'sent')->pluck('stage')->all()
        );
    }

    public function test_reminders_are_not_duplicated_on_a_second_run(): void
    {
        HabilitationExpiration::factory()->create(['expires_at' => today()->addDays(7)->toDateString()]);

        $this->artisan('habilitation:send-reminders')->assertSuccessful();
        $this->artisan('habilitation:send-reminders')->assertSuccessful();

        Mail::assertSent(HabilitationExpirationReminder::class, 1);
        $this->assertDatabaseCount('habilitation_reminder_logs', 1);
    }

    public function test_dry_run_does_not_send_or_log(): void
    {
        HabilitationExpiration::factory()->create(['expires_at' => today()->addDays(15)->toDateString()]);

        $this->artisan('habilitation:send-reminders', ['--dry-run' => true])
            ->expectsOutputToContain('[Simulación] Recordatorios enviados: 1')
            ->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertDatabaseCount('habilitation_reminder_logs', 0);
    }

    public function test_affiliate_who_already_uploaded_a_document_is_not_reminded(): void
    {
        $expiration = HabilitationExpiration::factory()->create(['expires_at' => today()->addDays(7)->toDateString(), 'kind' => HabilitationDocumentKind::Policy]);
        HabilitationDocument::factory()->policy()->create(['document_number' => $expiration->document_number]);

        $this->artisan('habilitation:send-reminders')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_reminder_date_option_uses_reference_date(): void
    {
        HabilitationExpiration::factory()->create(['expires_at' => '2026-12-01']);

        $this->artisan('habilitation:send-reminders', ['--date' => '2026-11-01'])->assertSuccessful();

        Mail::assertSent(HabilitationExpirationReminder::class, fn ($mail) => $mail->daysLeft === 30);
    }

    public function test_weekly_digest_goes_to_configured_recipients_with_spreadsheet(): void
    {
        config(['habilitation.digest_recipients' => ['talento@example.com']]);
        HabilitationExpiration::factory()->create(['expires_at' => today()->subDays(2)->toDateString()]);
        HabilitationExpiration::factory()->create(['expires_at' => today()->addDays(10)->toDateString()]);
        HabilitationExpiration::factory()->create(['expires_at' => today()->addDays(90)->toDateString()]);

        $this->artisan('habilitation:send-weekly-digest')
            ->expectsOutputToContain('Vencidos: 1. Próximos a vencer: 1.')
            ->assertSuccessful();

        Mail::assertSent(HabilitationWeeklyDigest::class, function (HabilitationWeeklyDigest $mail) {
            return $mail->hasTo('talento@example.com')
                && $mail->summary['expired'] === 1
                && str_starts_with($mail->spreadsheet, 'PK');
        });

        $this->artisan('habilitation:send-weekly-digest')->assertSuccessful();
        Mail::assertSent(HabilitationWeeklyDigest::class, 1);
    }

    public function test_weekly_digest_defaults_to_users_with_manage_permission(): void
    {
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $manager = User::factory()->create(['email' => 'th@example.com']);
        $manager->givePermissionTo('habilitation.manage');
        User::factory()->create();

        $this->artisan('habilitation:send-weekly-digest')->assertSuccessful();

        Mail::assertSent(HabilitationWeeklyDigest::class, 1);
        Mail::assertSent(HabilitationWeeklyDigest::class, fn ($mail) => $mail->hasTo('th@example.com'));
    }
}
