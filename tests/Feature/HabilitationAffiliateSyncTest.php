<?php

namespace Tests\Feature;

use App\Contracts\HabilitationExpirationSource;
use App\Models\ApiToken;
use App\Models\HabilitationAffiliateSnapshot;
use App\Models\HabilitationDocument;
use App\Models\HabilitationExpiration;
use App\Models\User;
use App\Services\Habilitation\HabilitationAffiliateSyncService;
use App\Services\Habilitation\HabilitationComplianceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_admin_affiliate_file_fetches_prosanet_and_reports_the_status(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo('habilitation.view');
        $plainToken = 'test-plain-'.Str::random(48);
        ApiToken::query()->create(['user_id' => $user->id, 'name' => 'phpunit', 'token' => hash('sha256', $plainToken), 'expires_at' => now()->addDay()]);
        $this->withCredentials()->withUnencryptedCookie('prosalud_auth_token', $plainToken);

        $this->prosanetAffiliate('555', [['HIGIENE DE MANOS', '2027-06-01']]);
        HabilitationDocument::factory()->preValidated()->create(['document_number' => '555', 'hospital' => 'HMFS - BELLO', 'process' => 'AUXILIAR DE ENFERMERIA - CIRUGIA']);

        $this->getJson('/api/admin/habilitation/affiliates/555')
            ->assertOk()
            ->assertJsonPath('data.prosanet.status', 'synced')
            ->assertJsonPath('data.checklist.compliant', 1);
    }
}
