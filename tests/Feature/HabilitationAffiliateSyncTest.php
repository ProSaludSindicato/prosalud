<?php

namespace Tests\Feature;

use App\Contracts\HabilitationExpirationSource;
use App\Jobs\SyncHabilitationExpirationsJob;
use App\Models\ApiToken;
use App\Models\HabilitationAffiliateSnapshot;
use App\Models\HabilitationDocument;
use App\Models\HabilitationExpiration;
use App\Models\User;
use App\Services\Habilitation\HabilitationAffiliateSyncService;
use App\Services\Habilitation\HabilitationComplianceService;
use App\Services\Habilitation\HabilitationFullSyncService;
use App\Services\Habilitation\HabilitationReminderService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class HabilitationAffiliateSyncTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $records = [];

    private bool $sourceDown = false;

    public bool $failFetch = false;

    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-21 08:00:00');
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $this->seed(\Database\Seeders\HabilitationCatalogSeeder::class);

        $test = $this;
        $this->app->instance(HabilitationExpirationSource::class, new class($test) implements HabilitationExpirationSource
        {
            public function __construct(private HabilitationAffiliateSyncTest $test) {}

            public function fetch(): iterable
            {
                return array_values($this->test->sourceRecords());
            }

            public function fetchAffiliate(string $documentNumber): ?array
            {
                return $this->test->sourceAffiliate($documentNumber);
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function sourceRecords(): array
    {
        if ($this->failFetch) {
            throw new RuntimeException('ProSanet no responde');
        }

        return $this->records;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function sourceAffiliate(string $documentNumber): ?array
    {
        $this->calls++;

        if ($this->sourceDown) {
            throw new RuntimeException('ProSanet no responde');
        }

        return $this->records[$documentNumber] ?? null;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $courses  [nombre en ProSanet, vencimiento]
     */
    private function prosanetAffiliate(string $documentNumber, array $courses): void
    {
        $this->records[$documentNumber] = [
            'affiliate' => [
                'document_type' => 'CC', 'document_number' => $documentNumber, 'full_name' => 'ANA RUIZ', 'email' => 'ana@example.com',
                'hospital' => 'HMFS - BELLO', 'process' => 'AUXILIAR DE ENFERMERIA - CIRUGIA',
            ],
            'items' => array_map(fn (array $course) => [
                'kind' => 'course', 'item_name' => $course[0], 'issued_at' => '2025-06-01', 'expires_at' => $course[1], 'source_status' => 'Vigente',
            ], $courses),
        ];
    }

    public function test_affiliate_without_local_data_is_fetched_from_prosanet(): void
    {
        $this->prosanetAffiliate('555', [['HIGIENE DE MANOS', '2027-06-01']]);

        $result = app(HabilitationAffiliateSyncService::class)->ensureFresh('555');

        $this->assertSame('synced', $result['status']);
        $this->assertSame('HMFS - BELLO', HabilitationAffiliateSnapshot::query()->where('document_number', '555')->value('hospital'));
        $this->assertSame(1, HabilitationExpiration::query()->where('document_number', '555')->count());
    }

    public function test_recent_data_is_reused_and_old_data_is_refreshed(): void
    {
        $this->prosanetAffiliate('555', [['HIGIENE DE MANOS', '2027-06-01']]);
        $service = app(HabilitationAffiliateSyncService::class);

        $service->ensureFresh('555');
        $service->ensureFresh('555');
        $this->assertSame(1, $this->calls);

        Carbon::setTestNow('2026-11-21 21:00:00');
        $this->prosanetAffiliate('555', [['HUMANIZACION', '2027-06-01']]);
        $service->ensureFresh('555');

        $this->assertSame(2, $this->calls);
        $this->assertSame(['HUMANIZACION'], HabilitationExpiration::query()->where('document_number', '555')->pluck('item_name')->all());
    }

    public function test_unavailable_and_unknown_affiliates_are_reported(): void
    {
        $service = app(HabilitationAffiliateSyncService::class);

        $this->assertSame('not_found', $service->ensureFresh('999')['status']);

        $this->sourceDown = true;
        $this->assertSame('unavailable', $service->ensureFresh('999')['status']);
    }

    public function test_course_valid_in_prosanet_is_not_missing_even_if_not_uploaded(): void
    {
        $this->prosanetAffiliate('555', [['HIGIENE DE MANOS', '2027-06-01'], ['HUMANIZACION', '2026-01-01']]);
        app(HabilitationAffiliateSyncService::class)->ensureFresh('555');
        $documents = collect([HabilitationDocument::factory()->preValidated(['course_prosanet_id' => 27])->create(['document_number' => '555'])]);

        $checklist = app(HabilitationComplianceService::class)->checklistFor('555', $documents);
        $items = collect($checklist['items'])->keyBy('course_prosanet_id');

        $this->assertSame('valid', $items[23]['status']);
        $this->assertSame('prosanet', $items[23]['source']);
        $this->assertSame('expired', $items[22]['status']);
        $this->assertSame('missing', $items[27]['status']);
        $this->assertNotNull($items[27]['document_id']);
        $this->assertNotNull($checklist['prosanet_synced_at']);
    }

    public function test_renewal_of_a_course_valid_in_prosanet_is_listed_for_review(): void
    {
        $this->prosanetAffiliate('555', [['HIGIENE DE MANOS', '2027-01-15']]);
        app(HabilitationAffiliateSyncService::class)->ensureFresh('555');
        $renewal = HabilitationDocument::factory()->preValidated(['course_prosanet_id' => 23, 'expires_at' => '2028-08-01'])->create(['document_number' => '555']);

        $checklist = app(HabilitationComplianceService::class)->checklistFor('555', collect([$renewal]));
        $hygiene = collect($checklist['items'])->firstWhere('course_prosanet_id', 23);

        $this->assertSame('valid', $hygiene['status']);
        $this->assertSame($renewal->id, $hygiene['document_id']);
        $this->assertSame(1, $checklist['in_review']);
    }

    public function test_measles_certificate_covers_both_equivalent_requirements(): void
    {
        $this->prosanetAffiliate('555', []);
        app(HabilitationAffiliateSyncService::class)->ensureFresh('555');
        $approved = HabilitationDocument::factory()->approved()->create([
            'document_number' => '555',
            'extracted_data' => ['course_prosanet_id' => 48, 'issued_at' => '2026-08-01', 'expires_at' => '2028-08-01'],
        ]);

        $checklist = app(HabilitationComplianceService::class)->checklistFor('555', collect([$approved]));
        $items = collect($checklist['items'])->keyBy('course_prosanet_id');

        $this->assertSame('valid', $items[47]['status']);
        $this->assertSame('valid', $items[48]['status']);
        $this->assertSame($approved->id, $items[47]['document_id']);
        $this->assertSame($approved->id, $items[48]['document_id']);
    }

    private function signIn(string $permission = 'habilitation.view'): User
    {
        $user = User::factory()->create(['name' => 'Talento Humano']);
        $user->givePermissionTo($permission);
        $plainToken = 'test-plain-'.Str::random(48);
        ApiToken::query()->create(['user_id' => $user->id, 'name' => 'phpunit', 'token' => hash('sha256', $plainToken), 'expires_at' => now()->addDay()]);
        $this->withCredentials()->withUnencryptedCookie('prosalud_auth_token', $plainToken);

        return $user;
    }

    public function test_admin_affiliate_file_fetches_prosanet_and_reports_the_status(): void
    {
        $this->signIn();

        $this->prosanetAffiliate('555', [['HIGIENE DE MANOS', '2027-06-01']]);
        HabilitationDocument::factory()->preValidated()->create(['document_number' => '555', 'hospital' => 'HMFS - BELLO', 'process' => 'AUXILIAR DE ENFERMERIA - CIRUGIA']);

        $this->getJson('/api/admin/habilitation/affiliates/555')
            ->assertOk()
            ->assertJsonPath('data.prosanet.status', 'synced')
            ->assertJsonPath('data.checklist.compliant', 1);
    }

    public function test_searching_a_document_not_synced_yet_fetches_it_from_prosanet(): void
    {
        $this->signIn();
        $this->prosanetAffiliate('5550001', [['HIGIENE DE MANOS', '2027-06-01']]);

        $this->getJson('/api/admin/habilitation/expirations?window=all&search=5550001')
            ->assertOk()
            ->assertJsonPath('prosanet_lookup.status', 'synced')
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/admin/habilitation/expirations?window=all&search=5550001')->assertJsonPath('prosanet_lookup', null);
        $this->getJson('/api/admin/habilitation/expirations?window=all&search=ANA')->assertJsonPath('prosanet_lookup', null);
        $this->assertSame(1, $this->calls);
    }

    public function test_compliance_search_reports_affiliates_unknown_to_prosanet(): void
    {
        $this->signIn();

        $this->getJson('/api/admin/habilitation/compliance?search=99999')
            ->assertOk()
            ->assertJsonPath('prosanet_lookup.status', 'not_found')
            ->assertJsonCount(0, 'data');
    }

    public function test_manager_can_start_a_manual_full_sync(): void
    {
        Cache::flush();
        Queue::fake();
        $this->signIn('habilitation.manage');

        $this->postJson('/api/admin/habilitation/sync')
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.requested_by', 'Talento Humano');
        Queue::assertPushed(SyncHabilitationExpirationsJob::class);

        $this->postJson('/api/admin/habilitation/sync')->assertStatus(409);
    }

    public function test_viewer_cannot_start_a_manual_sync(): void
    {
        $this->signIn();

        $this->postJson('/api/admin/habilitation/sync')->assertForbidden();
        $this->getJson('/api/admin/habilitation/sync')->assertOk()->assertJsonPath('data.status', 'never');
    }

    public function test_full_sync_records_the_last_run(): void
    {
        Cache::flush();
        $this->prosanetAffiliate('555', [['HIGIENE DE MANOS', '2027-06-01'], ['HUMANIZACION', '2027-01-01']]);

        (new SyncHabilitationExpirationsJob('Talento Humano'))->handle(app(HabilitationFullSyncService::class));

        $status = app(HabilitationFullSyncService::class)->status();
        $this->assertSame('completed', $status['status']);
        $this->assertSame('manual', $status['trigger']);
        $this->assertSame(1, $status['affiliates']);
        $this->assertSame(2, $status['expirations']);
        $this->assertFalse(app(HabilitationFullSyncService::class)->isInProgress());
    }

    public function test_failed_full_sync_is_recorded(): void
    {
        Cache::flush();
        $this->failFetch = true;

        try {
            app(HabilitationFullSyncService::class)->run(HabilitationFullSyncService::TRIGGER_SCHEDULED);
        } catch (RuntimeException) {
        }

        $status = app(HabilitationFullSyncService::class)->status();
        $this->assertSame('failed', $status['status']);
        $this->assertSame('ProSanet no responde', $status['error']);
    }

    public function test_expirations_are_grouped_by_affiliate_with_the_most_urgent_first(): void
    {
        $this->signIn();
        HabilitationExpiration::factory()->create(['document_number' => '111', 'full_name' => 'ANA', 'item_name' => 'HUMANIZACION', 'expires_at' => today()->addDays(20)]);
        HabilitationExpiration::factory()->create(['document_number' => '111', 'full_name' => 'ANA', 'item_name' => 'UCI', 'expires_at' => today()->addDays(10)]);
        HabilitationExpiration::factory()->create(['document_number' => '222', 'full_name' => 'LUIS', 'item_name' => 'HUMANIZACION', 'expires_at' => today()->subDays(5)]);
        HabilitationExpiration::factory()->create([
            'document_number' => '222', 'full_name' => 'LUIS', 'item_name' => 'CODIGO FUCSIA',
            'expires_at' => today()->subDays(200), 'has_registered_expiration' => false,
        ]);

        $this->getJson('/api/admin/habilitation/expiration-groups?window=30')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.document_number', '111')
            ->assertJsonPath('data.0.total', 2)
            ->assertJsonPath('data.0.next_expires_at', today()->addDays(10)->toDateString())
            ->assertJsonPath('data.0.items.0.item_name', 'UCI');

        $this->getJson('/api/admin/habilitation/expiration-groups?window=all')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.document_number', '222')
            ->assertJsonPath('data.0.expired_count', 1)
            ->assertJsonPath('data.0.total', 2)
            ->assertJsonPath('data.1.document_number', '111');

        $this->getJson('/api/admin/habilitation/expiration-groups?window=expired')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.total', 1)
            ->assertJsonPath('data.0.items.0.item_name', 'HUMANIZACION');
    }

    public function test_expiration_tables_honor_rows_per_page(): void
    {
        $this->signIn();
        foreach (range(1, 12) as $index) {
            HabilitationExpiration::factory()->create(['document_number' => (string) (1000 + $index), 'expires_at' => today()->addDays($index)]);
        }

        $this->getJson('/api/admin/habilitation/expiration-groups?window=30&per_page=10')
            ->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.last_page', 2);
        $this->getJson('/api/admin/habilitation/reminder-logs?per_page=30')->assertOk()->assertJsonPath('meta.per_page', 30);
        $this->getJson('/api/admin/habilitation/compliance?per_page=50')->assertOk()->assertJsonPath('meta.per_page', 50);
    }

    public function test_affiliates_without_active_agreement_are_left_out_of_expirations_and_reminders(): void
    {
        Mail::fake();
        $this->signIn();
        HabilitationAffiliateSnapshot::factory()->withoutActiveAgreement()->create(['document_number' => '3330001']);
        HabilitationExpiration::factory()->create(['document_number' => '3330001', 'expires_at' => today()->addDays(30)]);
        HabilitationExpiration::factory()->create(['document_number' => '3330002', 'expires_at' => today()->addDays(30)]);

        $this->getJson('/api/admin/habilitation/expiration-groups?window=30')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.document_number', '3330002');

        $result = app(HabilitationReminderService::class)->sendDueReminders(today());
        $this->assertSame(1, $result['sent']);
    }

    public function test_searching_an_affiliate_without_active_agreement_explains_why_it_is_missing(): void
    {
        $this->signIn();
        $this->records['4440001'] = [
            'affiliate' => ['document_type' => 'CC', 'document_number' => '4440001', 'full_name' => 'RETIRADO', 'email' => null, 'hospital' => null, 'process' => null, 'has_active_agreement' => false],
            'items' => [['kind' => 'course', 'item_name' => 'HUMANIZACION', 'issued_at' => '2025-01-01', 'expires_at' => '2027-01-01', 'source_status' => 'Vigente']],
        ];

        $this->getJson('/api/admin/habilitation/expiration-groups?window=all&search=4440001')
            ->assertOk()
            ->assertJsonPath('prosanet_lookup.status', 'inactive')
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/admin/habilitation/compliance?search=4440001')->assertJsonPath('prosanet_lookup.status', 'inactive');
        $this->assertSame(1, $this->calls);
    }
}
