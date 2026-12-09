<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\ConvenioEmailTracking;
use App\Models\ConvenioPresidentSignBatch;
use App\Models\ConvenioTrackingActivity;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConvenioManualStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private function apiCookieForUser(User $user): string
    {
        $plainToken = 'test-plain-'.Str::random(48);
        ApiToken::query()->create([
            'user_id' => $user->id,
            'name' => 'phpunit',
            'token' => hash('sha256', $plainToken),
            'expires_at' => now()->addDay(),
        ]);

        return $plainToken;
    }

    public function test_statistics_includes_signing_derived_and_by_sede(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $user = User::factory()->create();
        $user->givePermissionTo('document_signing.view');

        ConvenioEmailTracking::factory()->create([
            'estado' => 'enviado',
            'sede' => 'BELLO',
            'signing_estado' => ConvenioEmailTracking::SIGNING_PENDIENTE_FIRMA,
        ]);
        ConvenioEmailTracking::factory()->create([
            'estado' => 'enviado',
            'sede' => 'BELLO',
            'signing_estado' => ConvenioEmailTracking::SIGNING_FIRMADO_AFILIADO,
        ]);
        ConvenioEmailTracking::factory()->create([
            'estado' => 'enviado',
            'sede' => 'COPACABANA',
            'signing_estado' => ConvenioEmailTracking::SIGNING_COMPLETADO,
        ]);
        ConvenioEmailTracking::factory()->create([
            'estado' => 'enviado',
            'sede' => '   ',
            'signing_estado' => ConvenioEmailTracking::SIGNING_RECHAZADO,
        ]);

        $plainToken = $this->apiCookieForUser($user);

        $response = $this->call('GET', '/api/convenios-manual/statistics', [], [
            'prosalud_auth_token' => $plainToken,
        ], [], ['HTTP_ACCEPT' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.signing_derived.pendientes_firma', 1)
            ->assertJsonPath('data.signing_derived.firmados_afiliado_o_finalizados', 2);

        $bySede = $response->json('data.by_sede');
        $this->assertIsArray($bySede);
        $bello = collect($bySede)->firstWhere('sede', 'BELLO');
        $this->assertNotNull($bello);
        $this->assertSame(2, $bello['total']);
        $this->assertSame(1, $bello['pendiente_firma']);
        $this->assertSame(1, $bello['firmado_afiliado']);

        $sinSede = collect($bySede)->firstWhere('sede', 'Sin sede');
        $this->assertNotNull($sinSede);
        $this->assertSame(1, $sinSede['rechazado']);

        $response->assertJsonPath('data.satisfaction.ratings_count', 0)
            ->assertJsonPath('data.satisfaction.eligible_count', 2)
            ->assertJsonPath('data.satisfaction.average', null);
        $this->assertSame(0, $bello['satisfaction_count']);
        $this->assertNull($bello['satisfaction_average']);
    }

    public function test_statistics_exclude_test_records(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $user = User::factory()->create();
        $user->givePermissionTo('document_signing.view');

        ConvenioEmailTracking::factory()->create([
            'estado' => 'enviado',
            'is_test' => false,
        ]);
        ConvenioEmailTracking::factory()->test()->create([
            'estado' => 'enviado',
        ]);

        $response = $this->call('GET', '/api/convenios-manual/statistics', [], [
            'prosalud_auth_token' => $this->apiCookieForUser($user),
        ], [], ['HTTP_ACCEPT' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.sent', 1);
    }

    public function test_statistics_filters_by_semester_period(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->travelTo(now()->setDate(2026, 9, 4)->setTime(12, 0));

        $user = User::factory()->create();
        $user->givePermissionTo('document_signing.view');

        ConvenioEmailTracking::factory()->create([
            'estado' => 'enviado',
            'created_at' => '2026-08-15 10:00:00',
        ]);
        ConvenioEmailTracking::factory()->create([
            'estado' => 'enviado',
            'created_at' => '2026-02-10 10:00:00',
        ]);

        $response = $this->call('GET', '/api/convenios-manual/statistics', [
            'periodo' => '20262',
        ], [
            'prosalud_auth_token' => $this->apiCookieForUser($user),
        ], [], ['HTTP_ACCEPT' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('filter_options.current', '20262');
        $this->assertContains('20261', $response->json('filter_options.periodos'));
    }

    public function test_statistics_include_process_times_in_hours(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('document_signing.view');

        foreach ([[2, 4, 6], [4, 8, 10]] as [$affiliateHours, $presidentHours, $completedHours]) {
            $sentAt = now()->subDays(3)->startOfHour();
            ConvenioEmailTracking::factory()->create([
                'estado' => 'enviado',
                'signing_estado' => ConvenioEmailTracking::SIGNING_COMPLETADO,
                'enviado_at' => $sentAt,
                'firmado_afiliado_at' => $sentAt->copy()->addHours($affiliateHours),
                'firmado_presidente_at' => $sentAt->copy()->addHours($presidentHours),
                'completed_at' => $sentAt->copy()->addHours($completedHours),
            ]);
        }

        ConvenioEmailTracking::factory()->create([
            'estado' => 'enviado',
            'signing_estado' => ConvenioEmailTracking::SIGNING_PENDIENTE_FIRMA,
            'enviado_at' => now(),
        ]);

        $this->statisticsAs($viewer)
            ->assertOk()
            ->assertJsonPath('data.process_times.envio_a_firma_afiliado.average_hours', 3)
            ->assertJsonPath('data.process_times.envio_a_firma_afiliado.count', 2)
            ->assertJsonPath('data.process_times.firma_afiliado_a_firma_presidente.average_hours', 3)
            ->assertJsonPath('data.process_times.firma_presidente_a_completado.average_hours', 2)
            ->assertJsonPath('data.process_times.envio_a_completado.average_hours', 8);
    }

    public function test_statistics_process_times_are_null_without_data(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('document_signing.view');

        $this->statisticsAs($viewer)
            ->assertOk()
            ->assertJsonPath('data.process_times.envio_a_completado.average_hours', null)
            ->assertJsonPath('data.process_times.envio_a_completado.count', 0)
            ->assertJsonPath('data.management.users', [])
            ->assertJsonPath('data.management.president_sign_batches', 0)
            ->assertJsonPath('data.management.average_batch_size', null);
    }

    public function test_statistics_include_management_work_per_user(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('document_signing.view');
        $reviewer = User::factory()->create(['name' => 'Revisora']);
        $generator = User::factory()->create(['name' => 'Generador']);

        $batch = ConvenioPresidentSignBatch::query()->create([
            'requested_by_user_id' => $reviewer->id,
            'scope' => ConvenioPresidentSignBatch::SCOPE_ALL,
            'total' => 3,
            'status' => ConvenioPresidentSignBatch::STATUS_FINISHED,
            'require_review' => true,
        ]);

        $signedAt = now()->subDay()->startOfHour();
        $trackings = collect(range(1, 3))->map(fn (): ConvenioEmailTracking => ConvenioEmailTracking::factory()->create([
            'estado' => 'enviado',
            'signing_estado' => ConvenioEmailTracking::SIGNING_COMPLETADO,
            'generated_by_user_id' => $generator->id,
            'president_sign_requested_by_user_id' => $reviewer->id,
            'president_sign_batch_id' => $batch->id,
            'completed_by_user_id' => $reviewer->id,
            'firmado_presidente_at' => $signedAt,
            'completed_at' => $signedAt->copy()->addMinutes(30),
        ]));

        $rejected = ConvenioEmailTracking::factory()->create([
            'estado' => 'enviado',
            'signing_estado' => ConvenioEmailTracking::SIGNING_ERROR_FIRMA_PRESIDENTE,
            'generated_by_user_id' => $generator->id,
        ]);

        ConvenioTrackingActivity::factory()->create([
            'convenio_email_tracking_id' => $trackings[0]->id,
            'user_id' => $reviewer->id,
            'action' => ConvenioTrackingActivity::ACTION_COMPLETED,
            'source' => ConvenioTrackingActivity::SOURCE_WEB,
        ]);
        foreach ([$trackings[1], $trackings[2]] as $tracking) {
            ConvenioTrackingActivity::factory()->create([
                'convenio_email_tracking_id' => $tracking->id,
                'user_id' => $reviewer->id,
                'action' => ConvenioTrackingActivity::ACTION_COMPLETED,
                'source' => ConvenioTrackingActivity::SOURCE_WEB_BULK,
            ]);
        }
        ConvenioTrackingActivity::factory()->create([
            'convenio_email_tracking_id' => $rejected->id,
            'user_id' => $reviewer->id,
            'action' => ConvenioTrackingActivity::ACTION_REVIEW_REJECTED,
            'source' => ConvenioTrackingActivity::SOURCE_WEB,
        ]);

        $response = $this->statisticsAs($viewer)->assertOk()
            ->assertJsonPath('data.management.president_sign_batches', 1)
            ->assertJsonPath('data.management.average_batch_size', 3);

        $users = collect($response->json('data.management.users'))->keyBy('user.name');
        $this->assertCount(2, $users);

        $reviewerRow = $users['Revisora'];
        $this->assertSame(3, $reviewerRow['completed']);
        $this->assertSame(1, $reviewerRow['completed_individual']);
        $this->assertSame(2, $reviewerRow['completed_bulk']);
        $this->assertSame(1, $reviewerRow['review_rejected']);
        $this->assertSame(3, $reviewerRow['president_sign_requested']);
        $this->assertEquals(0.5, $reviewerRow['average_review_hours']);
        $this->assertNotNull($reviewerRow['last_activity_at']);

        $generatorRow = $users['Generador'];
        $this->assertSame(4, $generatorRow['generated']);
        $this->assertSame(0, $generatorRow['completed']);
        $this->assertNull($generatorRow['average_review_hours']);
    }

    public function test_management_metrics_exclude_test_records(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('document_signing.view');
        $reviewer = User::factory()->create();

        $testTracking = ConvenioEmailTracking::factory()->create([
            'estado' => 'enviado',
            'is_test' => true,
            'signing_estado' => ConvenioEmailTracking::SIGNING_COMPLETADO,
            'completed_by_user_id' => $reviewer->id,
        ]);
        ConvenioTrackingActivity::factory()->create([
            'convenio_email_tracking_id' => $testTracking->id,
            'user_id' => $reviewer->id,
        ]);

        $this->statisticsAs($viewer)
            ->assertOk()
            ->assertJsonPath('data.management.users', []);
    }

    private function statisticsAs(User $user): \Illuminate\Testing\TestResponse
    {
        return $this->call('GET', '/api/convenios-manual/statistics', [], [
            'prosalud_auth_token' => $this->apiCookieForUser($user),
        ], [], ['HTTP_ACCEPT' => 'application/json']);
    }
}
