<?php

namespace App\Services\Habilitation;

use App\Enums\HabilitationDocumentKind;
use App\Enums\HabilitationDocumentStatus;
use App\Models\HabilitationAffiliateSnapshot;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationDocument;
use App\Models\HabilitationExpiration;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Cumplimiento del checklist de cursos obligatorios según el hospital y el cargo del afiliado.
 *
 * Considera lo registrado en ProSanet (snapshot de vencimientos) y los documentos ya aprobados
 * en la plataforma que aún no se reflejan en ProSanet.
 */
class HabilitationComplianceService
{
    public const STATUS_VALID = 'valid';

    public const STATUS_EXPIRING = 'expiring';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_MISSING = 'missing';

    public const STATUS_NO_EXPIRATION = 'no_expiration_registered';

    public const PENDING_STATUSES = [self::STATUS_MISSING, self::STATUS_EXPIRED];

    private const EXPIRING_DAYS = 30;

    private const POLICY_PROSANET_ID = 46;

    public function __construct(private HabilitationCatalogService $catalog) {}

    /**
     * @return array{
     *     profile: array{id: int, name: string, hospital: string}|null,
     *     items: list<array{course_prosanet_id: ?int, course_name: string, status: string, expires_at: ?string, source: ?string}>,
     *     required: int, compliant: int, percent: ?int, pending: int
     * }
     */
    public function forSnapshot(HabilitationAffiliateSnapshot $snapshot, ?CarbonInterface $today = null, ?Collection $approved = null): array
    {
        $today ??= today();
        $profile = $this->catalog->resolveProfile($snapshot->hospital, $snapshot->process);

        if (! $profile) {
            return ['profile' => null, 'items' => [], 'required' => 0, 'compliant' => 0, 'percent' => null, 'pending' => 0];
        }

        $expirations = $snapshot->relationLoaded('expirations')
            ? $snapshot->expirations
            : HabilitationExpiration::query()->where('document_number', $snapshot->document_number)->get();
        $approved ??= HabilitationDocument::query()
            ->where('document_number', $snapshot->document_number)
            ->where('status', HabilitationDocumentStatus::Approved)
            ->get();

        $items = $profile->courseTypes
            ->sortBy('prosanet_id')
            ->map(fn (HabilitationCourseType $course) => $this->itemFor($course, $expirations, $approved, $today))
            ->values()
            ->all();

        $required = count($items);
        $compliant = collect($items)->whereIn('status', [self::STATUS_VALID, self::STATUS_EXPIRING, self::STATUS_NO_EXPIRATION])->count();

        return [
            'profile' => ['id' => $profile->id, 'name' => $profile->name, 'hospital' => $profile->hospital->name],
            'items' => $items,
            'required' => $required,
            'compliant' => $compliant,
            'percent' => $required > 0 ? (int) round($compliant * 100 / $required) : null,
            'pending' => collect($items)->whereIn('status', self::PENDING_STATUSES)->count(),
        ];
    }

    /**
     * Cumplimiento de todos los afiliados sincronizados (opcionalmente filtrados por consulta), con carga anticipada.
     *
     * @param  callable(\Illuminate\Database\Eloquent\Builder<HabilitationAffiliateSnapshot>): void|null  $scope
     * @return Collection<int, array{snapshot: HabilitationAffiliateSnapshot, compliance: array<string, mixed>}>
     */
    public function forAll(?callable $scope = null, ?CarbonInterface $today = null): Collection
    {
        $query = HabilitationAffiliateSnapshot::query()->with('expirations')->orderBy('full_name');

        if ($scope) {
            $scope($query);
        }

        $snapshots = $query->get();
        $approved = HabilitationDocument::query()
            ->whereIn('document_number', $snapshots->pluck('document_number'))
            ->where('status', HabilitationDocumentStatus::Approved)
            ->get()
            ->groupBy('document_number');

        return $snapshots->map(fn (HabilitationAffiliateSnapshot $snapshot) => [
            'snapshot' => $snapshot,
            'compliance' => $this->forSnapshot($snapshot, $today, $approved->get($snapshot->document_number, collect())),
        ]);
    }

    /**
     * @param  Collection<int, HabilitationExpiration>  $expirations
     * @param  Collection<int, HabilitationDocument>  $approved
     * @return array{course_prosanet_id: ?int, course_name: string, status: string, expires_at: ?string, source: ?string}
     */
    private function itemFor(HabilitationCourseType $course, Collection $expirations, Collection $approved, CarbonInterface $today): array
    {
        $isPolicy = $course->prosanet_id === self::POLICY_PROSANET_ID;

        $candidates = $expirations
            ->filter(fn (HabilitationExpiration $expiration) => $expiration->habilitation_course_type_id === $course->id
                || ($isPolicy && $expiration->kind === HabilitationDocumentKind::Policy))
            ->map(fn (HabilitationExpiration $expiration) => [
                'expires_at' => $expiration->expires_at,
                'has_expiration' => $expiration->has_registered_expiration,
                'source' => 'prosanet',
            ]);

        $approved
            ->filter(fn (HabilitationDocument $document) => $isPolicy
                ? $document->kind === HabilitationDocumentKind::Policy
                : (int) ($document->effectiveData()['course_prosanet_id'] ?? 0) === $course->prosanet_id)
            ->each(function (HabilitationDocument $document) use (&$candidates) {
                $expiresAt = $document->effectiveData()['expires_at'] ?? null;
                $candidates->push([
                    'expires_at' => $expiresAt ? Carbon::parse($expiresAt) : null,
                    'has_expiration' => filled($expiresAt),
                    'source' => 'platform',
                ]);
            });

        // Prioridad: vigente con fecha (la más lejana), luego sin vencimiento registrado y por último vencido.
        $best = $candidates
            ->sortByDesc(function (array $candidate) use ($today) {
                if (! $candidate['has_expiration'] || $candidate['expires_at'] === null) {
                    return 2 * 10 ** 10;
                }

                $rank = $candidate['expires_at']->gte($today->copy()->startOfDay()) ? 3 : 1;

                return $rank * 10 ** 10 + $candidate['expires_at']->timestamp;
            })
            ->first();

        return [
            'course_prosanet_id' => $course->prosanet_id,
            'course_name' => $course->name,
            'status' => $this->statusOf($best, $today),
            'expires_at' => $best && $best['has_expiration'] ? $best['expires_at']?->toDateString() : null,
            'source' => $best['source'] ?? null,
        ];
    }

    /**
     * @param  array{expires_at: ?CarbonInterface, has_expiration: bool, source: string}|null  $candidate
     */
    private function statusOf(?array $candidate, CarbonInterface $today): string
    {
        return match (true) {
            $candidate === null => self::STATUS_MISSING,
            ! $candidate['has_expiration'] || $candidate['expires_at'] === null => self::STATUS_NO_EXPIRATION,
            $candidate['expires_at']->lt($today->copy()->startOfDay()) => self::STATUS_EXPIRED,
            $candidate['expires_at']->lte($today->copy()->addDays(self::EXPIRING_DAYS)) => self::STATUS_EXPIRING,
            default => self::STATUS_VALID,
        };
    }
}
