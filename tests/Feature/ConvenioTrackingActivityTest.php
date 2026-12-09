<?php

namespace Tests\Feature;

use App\Enums\ConvenioPdfStage;
use App\Jobs\ApplyPresidentSignatureJob;
use App\Models\ApiToken;
use App\Models\ConvenioEmailTracking;
use App\Models\ConvenioPresidentSignBatch;
use App\Models\ConvenioTrackingActivity;
use App\Models\User;
use App\Services\AutoSignApiService;
use App\Services\ConvenioCompletedEmailService;
use App\Services\ConvenioPdfStorageService;
use App\Services\ConvenioPresidentSignService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConvenioTrackingActivityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('prosalud-private');
        Mail::fake();
        RateLimiter::clear('convenio-email-send');
        config(['convenios.delivery_mode' => 'test']);
        $this->configureAutoSign(requireReview: true);
    }

    public function test_individual_complete_records_user_ip_and_user_agent(): void
    {
        [$user, $token] = $this->userWithPermission('document_signing.manage');
        $tracking = $this->trackingPendingReview();

        $this->call(
            'POST',
            '/api/convenios-manual/tracking/'.$tracking->id.'/complete',
            [],
            ['prosalud_auth_token' => $token],
            [],
            [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_USER_AGENT' => 'PHPUnit Browser',
                'REMOTE_ADDR' => '203.0.113.10',
            ],
        )->assertOk();

        $this->assertDatabaseHas('convenio_tracking_activities', [
            'convenio_email_tracking_id' => $tracking->id,
            'user_id' => $user->id,
            'action' => ConvenioTrackingActivity::ACTION_COMPLETED,
            'source' => ConvenioTrackingActivity::SOURCE_WEB,
            'from_estado' => ConvenioEmailTracking::SIGNING_PENDIENTE_REVISION,
            'to_estado' => ConvenioEmailTracking::SIGNING_COMPLETADO,
            'ip_address' => '203.0.113.10',
            'user_agent' => 'PHPUnit Browser',
        ]);
    }

    public function test_bulk_complete_records_bulk_source_for_each_tracking(): void
    {
        [$user, $token] = $this->userWithPermission('document_signing.manage');
        $first = $this->trackingPendingReview();
        $second = $this->trackingPendingReview();

        $this->call(
            'POST',
            '/api/convenios-manual/tracking/complete-bulk',
            ['tracking_ids' => [$first->id, $second->id]],
            ['prosalud_auth_token' => $token],
            [],
            ['HTTP_ACCEPT' => 'application/json'],
        )->assertOk()->assertJsonPath('accepted', 2);

        $activities = ConvenioTrackingActivity::query()
            ->where('action', ConvenioTrackingActivity::ACTION_COMPLETED)
            ->get();

        $this->assertCount(2, $activities);
        $this->assertTrue($activities->every(
            fn (ConvenioTrackingActivity $activity): bool => $activity->source === ConvenioTrackingActivity::SOURCE_WEB_BULK
                && $activity->user_id === $user->id
                && ($activity->metadata['bulk_size'] ?? null) === 2,
        ));
    }

    public function test_complete_failure_records_failed_attempt_and_keeps_pending(): void
    {
        [$user, $token] = $this->userWithPermission('document_signing.manage');
        $tracking = $this->trackingPendingReview();

        $this->mock(ConvenioCompletedEmailService::class, function ($mock): void {
            $mock->shouldReceive('send')->once()->andThrow(new \RuntimeException('SMTP caído'));
        });

        $this->call(
            'POST',
            '/api/convenios-manual/tracking/'.$tracking->id.'/complete',
            [],
            ['prosalud_auth_token' => $token],
            [],
            ['HTTP_ACCEPT' => 'application/json'],
        )->assertStatus(422);

        $this->assertSame(ConvenioEmailTracking::SIGNING_PENDIENTE_REVISION, $tracking->fresh()->signing_estado);
        $this->assertDatabaseHas('convenio_tracking_activities', [
            'convenio_email_tracking_id' => $tracking->id,
            'user_id' => $user->id,
            'action' => ConvenioTrackingActivity::ACTION_COMPLETE_FAILED,
        ]);
        $this->assertDatabaseMissing('convenio_tracking_activities', [
            'convenio_email_tracking_id' => $tracking->id,
            'action' => ConvenioTrackingActivity::ACTION_COMPLETED,
        ]);
    }

    public function test_review_error_records_rejecting_user(): void
    {
        [$user, $token] = $this->userWithPermission('document_signing.manage');
        $tracking = $this->trackingPendingReview();

        $this->call(
            'POST',
            '/api/convenios-manual/tracking/'.$tracking->id.'/review-error',
            ['reason' => 'Firma mal ubicada'],
            ['prosalud_auth_token' => $token],
            [],
            ['HTTP_ACCEPT' => 'application/json'],
        )->assertOk();

        $activity = ConvenioTrackingActivity::query()
            ->where('action', ConvenioTrackingActivity::ACTION_REVIEW_REJECTED)
            ->sole();

        $this->assertSame($user->id, $activity->user_id);
        $this->assertSame('Firma mal ubicada', $activity->metadata['reason']);
    }

    public function test_queue_records_president_sign_request_with_batch_and_review_flag(): void
    {
        Bus::fake([ApplyPresidentSignatureJob::class]);
        $user = User::factory()->create();
        $batch = ConvenioPresidentSignBatch::query()->create([
            'requested_by_user_id' => $user->id,
            'scope' => ConvenioPresidentSignBatch::SCOPE_IDS,
            'total' => 1,
            'status' => ConvenioPresidentSignBatch::STATUS_PROCESSING,
            'require_review' => true,
        ]);
        $tracking = $this->trackingReadyForPresidentSign();

        app(ConvenioPresidentSignService::class)->queue(
            $tracking,
            $user->id,
            $batch->id,
            ConvenioTrackingActivity::SOURCE_QUEUE,
        );

        $activity = ConvenioTrackingActivity::query()->sole();
        $this->assertSame(ConvenioTrackingActivity::ACTION_PRESIDENT_SIGN_REQUESTED, $activity->action);
        $this->assertSame($user->id, $activity->user_id);
        $this->assertSame($batch->id, $activity->president_sign_batch_id);
        $this->assertSame(ConvenioTrackingActivity::SOURCE_QUEUE, $activity->source);
        $this->assertNull($activity->ip_address);
        $this->assertTrue($activity->metadata['require_review']);
    }

    public function test_job_with_review_records_signed_activity_without_completion(): void
    {
        $tracking = $this->trackingSigningAsPresident();

        $this->runPresidentSignJob($tracking);

        $this->assertDatabaseHas('convenio_tracking_activities', [
            'convenio_email_tracking_id' => $tracking->id,
            'action' => ConvenioTrackingActivity::ACTION_PRESIDENT_SIGNED,
            'source' => ConvenioTrackingActivity::SOURCE_QUEUE,
            'user_id' => null,
            'to_estado' => ConvenioEmailTracking::SIGNING_PENDIENTE_REVISION,
        ]);
        $this->assertDatabaseMissing('convenio_tracking_activities', [
            'action' => ConvenioTrackingActivity::ACTION_AUTO_COMPLETED,
        ]);
    }

    public function test_job_without_review_records_auto_completion_distinct_from_manual(): void
    {
        $this->configureAutoSign(requireReview: false);
        $requester = User::factory()->create();
        $tracking = $this->trackingSigningAsPresident();
        $tracking->update(['president_sign_requested_by_user_id' => $requester->id]);

        $this->runPresidentSignJob($tracking);

        $tracking->refresh();
        $this->assertSame(ConvenioEmailTracking::SIGNING_COMPLETADO, $tracking->signing_estado);
        $this->assertSame($requester->id, $tracking->completed_by_user_id);

        $activity = ConvenioTrackingActivity::query()
            ->where('action', ConvenioTrackingActivity::ACTION_AUTO_COMPLETED)
            ->sole();
        $this->assertNull($activity->user_id);
        $this->assertSame($requester->id, $activity->metadata['requested_by_user_id']);
        $this->assertFalse($activity->metadata['require_review']);
    }

    public function test_job_failure_records_failed_activity(): void
    {
        $tracking = $this->trackingSigningAsPresident();

        (new ApplyPresidentSignatureJob($tracking->id))->failed(new \RuntimeException('API caída'));

        $this->assertDatabaseHas('convenio_tracking_activities', [
            'convenio_email_tracking_id' => $tracking->id,
            'action' => ConvenioTrackingActivity::ACTION_PRESIDENT_SIGN_FAILED,
            'to_estado' => ConvenioEmailTracking::SIGNING_ERROR_FIRMA_PRESIDENTE,
        ]);
    }

    public function test_job_failure_does_not_record_when_tracking_already_left_signing_state(): void
    {
        $tracking = $this->trackingPendingReview();

        (new ApplyPresidentSignatureJob($tracking->id))->failed(new \RuntimeException('API caída'));

        $this->assertDatabaseCount('convenio_tracking_activities', 0);
    }

    public function test_complete_rejected_command_records_console_activity(): void
    {
        $tracking = $this->trackingPendingReview();
        $tracking->update([
            'signing_estado' => ConvenioEmailTracking::SIGNING_ERROR_FIRMA_PRESIDENTE,
            'president_sign_last_error' => 'Rechazado durante la revisión del convenio.',
        ]);

        $this->artisan('convenios:complete-rejected', [
            'ids' => [$tracking->id],
            '--no-email' => true,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('convenio_tracking_activities', [
            'convenio_email_tracking_id' => $tracking->id,
            'action' => ConvenioTrackingActivity::ACTION_COMPLETED_BY_COMMAND,
            'source' => ConvenioTrackingActivity::SOURCE_CONSOLE,
            'user_id' => null,
        ]);
    }

    public function test_show_tracking_returns_completed_by_and_activity_timeline(): void
    {
        [$user, $token] = $this->userWithPermission('document_signing.view');
        $tracking = $this->trackingPendingReview();
        $tracking->update([
            'signing_estado' => ConvenioEmailTracking::SIGNING_COMPLETADO,
            'completed_by_user_id' => $user->id,
            'president_sign_requested_by_user_id' => $user->id,
        ]);
        ConvenioTrackingActivity::factory()->create([
            'convenio_email_tracking_id' => $tracking->id,
            'user_id' => $user->id,
        ]);

        $this->call(
            'GET',
            '/api/convenios-manual/tracking/'.$tracking->id,
            [],
            ['prosalud_auth_token' => $token],
            [],
            ['HTTP_ACCEPT' => 'application/json'],
        )->assertOk()
            ->assertJsonPath('data.completed_by.id', $user->id)
            ->assertJsonPath('data.president_sign_requested_by.id', $user->id)
            ->assertJsonCount(1, 'data.activities')
            ->assertJsonPath('data.activities.0.action', ConvenioTrackingActivity::ACTION_COMPLETED)
            ->assertJsonPath('data.activities.0.label', 'Completó la revisión')
            ->assertJsonPath('data.activities.0.user.id', $user->id);
    }

    public function test_show_batch_returns_completed_by_users_breakdown(): void
    {
        [$viewer, $token] = $this->userWithPermission('document_signing.manage');
        $reviewer = User::factory()->create(['name' => 'Revisora']);
        $other = User::factory()->create(['name' => 'Otra persona']);
        $batch = ConvenioPresidentSignBatch::query()->create([
            'requested_by_user_id' => $viewer->id,
            'scope' => ConvenioPresidentSignBatch::SCOPE_ALL,
            'total' => 3,
            'status' => ConvenioPresidentSignBatch::STATUS_FINISHED,
            'require_review' => true,
        ]);

        foreach ([$reviewer, $reviewer, $other] as $completer) {
            ConvenioEmailTracking::factory()->create([
                'signing_estado' => ConvenioEmailTracking::SIGNING_COMPLETADO,
                'president_sign_batch_id' => $batch->id,
                'completed_by_user_id' => $completer->id,
                'completed_at' => now(),
            ]);
        }

        $this->call(
            'GET',
            '/api/convenios-manual/president-sign-batches/'.$batch->id,
            [],
            ['prosalud_auth_token' => $token],
            [],
            ['HTTP_ACCEPT' => 'application/json'],
        )->assertOk()
            ->assertJsonPath('batch.requested_by.id', $viewer->id)
            ->assertJsonCount(2, 'batch.completed_by_users')
            ->assertJsonPath('batch.completed_by_users.0.user.name', 'Revisora')
            ->assertJsonPath('batch.completed_by_users.0.total', 2)
            ->assertJsonPath('batch.completed_by_users.1.user.name', 'Otra persona')
            ->assertJsonPath('batch.completed_by_users.1.total', 1);
    }

    private function runPresidentSignJob(ConvenioEmailTracking $tracking): void
    {
        Http::fake([
            'https://auto-sign.test/api/auto-sign' => Http::response('%PDF-1.4 signed-final', 200, [
                'Content-Type' => 'application/pdf',
            ]),
        ]);

        (new ApplyPresidentSignatureJob($tracking->id))->handle(
            app(AutoSignApiService::class),
            app(ConvenioPdfStorageService::class),
            app(ConvenioCompletedEmailService::class),
        );
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function userWithPermission(string $permission): array
    {
        $this->seed(RolePermissionSeeder::class);
        $user = User::factory()->create();
        $user->givePermissionTo($permission);

        $plainToken = 'test-plain-'.Str::random(48);
        ApiToken::query()->create([
            'user_id' => $user->id,
            'name' => 'phpunit',
            'token' => hash('sha256', $plainToken),
            'expires_at' => now()->addDay(),
        ]);

        return [$user, $plainToken];
    }

    private function trackingReadyForPresidentSign(): ConvenioEmailTracking
    {
        $tracking = ConvenioEmailTracking::factory()->create([
            'estado' => 'enviado',
            'signing_estado' => ConvenioEmailTracking::SIGNING_FIRMADO_AFILIADO,
            'firmado_afiliado_at' => now()->subDay(),
            'is_test' => true,
        ]);

        $path = app(ConvenioPdfStorageService::class)->storeFromContents(
            $tracking,
            ConvenioPdfStage::FirmadoAfiliado,
            '%PDF-1.4 affiliate-signed',
        );

        $tracking->update(['pdf_firmado_afiliado_path' => $path]);

        return $tracking->fresh();
    }

    private function trackingSigningAsPresident(): ConvenioEmailTracking
    {
        $tracking = $this->trackingReadyForPresidentSign();
        $tracking->update(['signing_estado' => ConvenioEmailTracking::SIGNING_FIRMANDO_PRESIDENTE]);

        return $tracking->fresh();
    }

    private function trackingPendingReview(): ConvenioEmailTracking
    {
        $tracking = $this->trackingReadyForPresidentSign();
        $path = app(ConvenioPdfStorageService::class)->storeFromContents(
            $tracking,
            ConvenioPdfStage::Final,
            '%PDF-1.4 final',
        );

        $tracking->update([
            'signing_estado' => ConvenioEmailTracking::SIGNING_PENDIENTE_REVISION,
            'pdf_final_path' => $path,
            'firmado_presidente_at' => now(),
        ]);

        return $tracking->fresh();
    }

    private function configureAutoSign(bool $requireReview): void
    {
        config([
            'convenio_signing.enabled' => true,
            'convenio_signing.auto_sign.enabled' => true,
            'convenio_signing.auto_sign.per_minute' => 8,
            'convenio_signing.president_sign_bulk_enabled' => true,
            'convenio_signing.president_sign_require_review' => $requireReview,
            'convenio_signing.president.search_text' => 'JORGE IVAN ÁLVAREZ SOTO',
            'convenio_signing.president.secondary_anchor' => 'PRESIDENTE',
            'convenio_signing.president.search_page' => 2,
            'convenio_signing.president.width' => 48,
            'convenio_signing.president.height' => 63,
            'convenio_signing.president.offset_x' => 0,
            'convenio_signing.president.offset_y' => -14,
            'convenio_signing.president.signature_path' => 'resources/signatures/presidente.png',
            'services.auto_sign.url' => 'https://auto-sign.test',
            'services.auto_sign.api_key' => 'test-auto-sign-key',
            'services.auto_sign.timeout' => 30,
            'services.auto_sign.connect_timeout' => 5,
            'services.auto_sign.verify_ssl' => false,
        ]);
    }
}
