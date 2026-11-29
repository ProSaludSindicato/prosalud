<?php

namespace App\Services\Habilitation;

use App\Enums\HabilitationDocumentKind;
use App\Enums\HabilitationDocumentStatus;
use App\Models\HabilitationAffiliateSnapshot;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationDocument;
use App\Models\HabilitationExpiration;
use App\Models\HabilitationRequirementProfile;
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

    /**
     * @var array<int, list<int>>
     */
    private array $equivalentCourseTypeIds = [];

    /**
     * @var array<int, list<HabilitationCourseType>>
     */
    private array $sortedCourses = [];

    public function __construct(private HabilitationCatalogService $catalog) {}

    /**
     * @return array{
     *     profile: array{id: int, name: string, hospital: string}|null,
     *     items: list<array{course_prosanet_id: ?int, course_name: string, status: string, expires_at: ?string, source: ?string}>,
     *     required: int, compliant: int, percent: ?int, pending: int
     * }
     */
    /**
     * @param  Collection<int, HabilitationExpiration|object>|null  $expirations  Vencimientos ya cargados (modelos o filas livianas).
     */
    public function forSnapshot(HabilitationAffiliateSnapshot $snapshot, ?CarbonInterface $today = null, ?Collection $approved = null, ?Collection $expirations = null): array
    {
        $today ??= today();
        $profile = $this->catalog->resolveProfile($snapshot->hospital, $snapshot->process);

        if (! $profile) {
            return ['profile' => null, 'items' => [], 'required' => 0, 'compliant' => 0, 'percent' => null, 'pending' => 0];
        }

        $expirations ??= $snapshot->relationLoaded('expirations')
            ? $snapshot->expirations
            : HabilitationExpiration::query()->where('document_number', $snapshot->document_number)->get();
        $approved ??= HabilitationDocument::query()
            ->where('document_number', $snapshot->document_number)
            ->where('status', HabilitationDocumentStatus::Approved)
            ->get();

        // Se indexa una sola vez por afiliado, con arreglos simples y fechas como texto (Y-m-d): con miles de afiliados,
        // filtrar los vencimientos y crear fechas por cada curso era lo que hacía lenta la pestaña de cumplimiento.
        $dates = ['today' => $today->toDateString(), 'expiring' => $today->copy()->addDays(self::EXPIRING_DAYS)->toDateString()];
        $byCourse = [];
        $policies = [];
        foreach ($expirations as $expiration) {
            $light = $this->lightExpiration($expiration);
            if ($light['is_policy']) {
                $policies[] = $light['expires_at'];
            }
            if ($light['course_type_id'] !== null) {
                $byCourse[$light['course_type_id']][] = $light['expires_at'];
            }
        }
        $approvedData = [];
        foreach ($approved as $document) {
            $approvedData[] = ['kind' => $document->kind, 'data' => $document->effectiveData()];
        }

        $items = [];
        $compliant = 0;
        $pending = 0;
        foreach ($this->sortedCourses($profile) as $course) {
            $item = $this->itemFor($course, $byCourse, $policies, $approvedData, $dates);
            $items[] = $item;
            $compliant += in_array($item['status'], [self::STATUS_VALID, self::STATUS_EXPIRING, self::STATUS_NO_EXPIRATION], true) ? 1 : 0;
            $pending += in_array($item['status'], self::PENDING_STATUSES, true) ? 1 : 0;
        }
        $required = count($items);

        return [
            'profile' => ['id' => $profile->id, 'name' => $profile->name, 'hospital' => $profile->hospital->name],
            'items' => $items,
            'required' => $required,
            'compliant' => $compliant,
            'percent' => $required > 0 ? (int) round($compliant * 100 / $required) : null,
            'pending' => $pending,
        ];
    }

    /**
     * Cumplimiento de los afiliados con convenio activo (opcionalmente filtrados por consulta), con carga anticipada.
     *
     * @param  callable(\Illuminate\Database\Eloquent\Builder<HabilitationAffiliateSnapshot>): void|null  $scope
     * @return Collection<int, array{snapshot: HabilitationAffiliateSnapshot, compliance: array<string, mixed>}>
     */
    public function forAll(?callable $scope = null, ?CarbonInterface $today = null): Collection
    {
        // Los afiliados sin convenio activo (retirados o inactivos) no tienen requisitos que cumplir.
        $query = HabilitationAffiliateSnapshot::query()->where('has_active_agreement', true)->orderBy('full_name');

        if ($scope) {
            $scope($query);
        }

        $snapshots = $query->get();

        // Solo se cargan los vencimientos de quienes tienen perfil, y como filas livianas: son miles.
        $withProfile = $snapshots
            ->filter(fn (HabilitationAffiliateSnapshot $snapshot) => $this->catalog->resolveProfile($snapshot->hospital, $snapshot->process) !== null)
            ->pluck('document_number');
        $expirations = $withProfile->chunk(1000)->flatMap(fn (Collection $chunk) => HabilitationExpiration::query()
            ->toBase()
            ->whereIn('document_number', $chunk->values()->all())
            ->get(['document_number', 'habilitation_course_type_id', 'kind', 'expires_at', 'has_registered_expiration']))
            ->groupBy('document_number');
        $approved = HabilitationDocument::query()
            ->whereIn('document_number', $withProfile)
            ->where('status', HabilitationDocumentStatus::Approved)
            ->get()
            ->groupBy('document_number');

        return $snapshots->map(fn (HabilitationAffiliateSnapshot $snapshot) => [
            'snapshot' => $snapshot,
            'compliance' => $this->forSnapshot(
                $snapshot,
                $today,
                $approved->get($snapshot->document_number, collect()),
                $expirations->get($snapshot->document_number, collect()),
            ),
        ]);
    }

    /**
     * Checklist del afiliado para la revisión: el cumplimiento oficial (ProSanet + aprobados) junto con el documento
     * cargado en la plataforma que cubre cada requisito, para identificar qué está en revisión y qué falta.
     *
     * @param  Collection<int, HabilitationDocument>  $documents  Documentos del afiliado en cualquier estado.
     * @return array{
     *     profile: array{id: int, name: string, hospital: string}|null,
     *     items: list<array{course_prosanet_id: ?int, course_name: string, status: string, expires_at: ?string, source: ?string, document_id: ?int, document_status: ?string}>,
     *     required: int, compliant: int, percent: ?int, pending: int, in_review: int, missing: int, extra_document_ids: list<int>, prosanet_synced_at: ?string
     * }
     */
    public function checklistFor(string $documentNumber, Collection $documents, ?HabilitationAffiliateSnapshot $snapshot = null): array
    {
        $latest = $documents->sortByDesc('id')->first();
        $snapshot ??= HabilitationAffiliateSnapshot::query()->where('document_number', $documentNumber)->first();
        $snapshot ??= new HabilitationAffiliateSnapshot(['document_number' => $documentNumber]);
        $snapshot->hospital ??= $latest?->hospital;
        $snapshot->process ??= $latest?->process;

        $compliance = $this->forSnapshot(
            $snapshot,
            null,
            $documents->filter(fn (HabilitationDocument $document) => $document->status === HabilitationDocumentStatus::Approved)->values(),
        );

        $candidates = $documents
            ->reject(fn (HabilitationDocument $document) => $document->status === HabilitationDocumentStatus::Rejected)
            ->sortByDesc('id');
        $matchedIds = [];

        $items = collect($compliance['items'])->map(function (array $item) use ($candidates, &$matchedIds) {
            // Un documento cubre un solo requisito, salvo los requisitos equivalentes entre sí (p. ej. los dos de sarampión).
            $document = $candidates->first(fn (HabilitationDocument $candidate) => $this->documentCovers($candidate, $item['course_prosanet_id'])
                && (! array_key_exists($candidate->id, $matchedIds)
                    || in_array($matchedIds[$candidate->id], $this->catalog->equivalentProsanetIds($item['course_prosanet_id']), true)));

            if ($document) {
                $matchedIds[$document->id] ??= $item['course_prosanet_id'];
            }

            return [...$item, 'document_id' => $document?->id, 'document_status' => $document?->status->value];
        });

        // Por revisar: requisitos con un documento pendiente de aprobar, sea nuevo o renovación de uno vigente en ProSanet.
        $reviewStatuses = [HabilitationDocumentStatus::Received->value, HabilitationDocumentStatus::Processing->value, HabilitationDocumentStatus::PreValidated->value, HabilitationDocumentStatus::NeedsReview->value];
        $hasPendingDocument = fn (array $item) => in_array($item['document_status'], $reviewStatuses, true);

        return [
            ...$compliance,
            'items' => $items->all(),
            'in_review' => $items->filter($hasPendingDocument)->count(),
            'missing' => $items->filter(fn (array $item) => in_array($item['status'], self::PENDING_STATUSES, true) && ! $hasPendingDocument($item))->count(),
            'extra_document_ids' => $documents->pluck('id')->diff(array_keys($matchedIds))->values()->all(),
            'prosanet_synced_at' => $snapshot->exists ? $snapshot->synced_at?->toIso8601String() : null,
        ];
    }

    private function documentCovers(HabilitationDocument $document, ?int $courseProsanetId): bool
    {
        if ($courseProsanetId === self::POLICY_PROSANET_ID) {
            return $document->kind === HabilitationDocumentKind::Policy;
        }

        return $document->kind === HabilitationDocumentKind::Course
            && in_array((int) ($document->effectiveData()['course_prosanet_id'] ?? 0), $this->catalog->equivalentProsanetIds($courseProsanetId), true);
    }

    /**
     * @param  Collection<int, HabilitationExpiration>  $expirations
     * @param  Collection<int, HabilitationDocument>  $approved
     * @return array{course_prosanet_id: ?int, course_name: string, status: string, expires_at: ?string, source: ?string}
     */
    /**
     * @param  array<int, list<?string>>  $byCourse  Fechas de vencimiento en ProSanet por tipo de curso (null = sin vencimiento).
     * @param  list<?string>  $policies  Fechas de vencimiento de las pólizas en ProSanet.
     * @param  list<array{kind: HabilitationDocumentKind, data: array<string, mixed>}>  $approved
     * @param  array{today: string, expiring: string}  $dates
     * @return array{course_prosanet_id: ?int, course_name: string, status: string, expires_at: ?string, source: ?string}
     */
    private function itemFor(HabilitationCourseType $course, array $byCourse, array $policies, array $approved, array $dates): array
    {
        $isPolicy = $course->prosanet_id === self::POLICY_PROSANET_ID;

        /** @var list<array{expires_at: ?string, source: string}> $candidates */
        $candidates = [];
        if ($isPolicy) {
            foreach ($policies as $expiresAt) {
                $candidates[] = ['expires_at' => $expiresAt, 'source' => 'prosanet'];
            }
        } else {
            foreach ($this->equivalentCourseTypeIds($course) as $courseTypeId) {
                foreach ($byCourse[$courseTypeId] ?? [] as $expiresAt) {
                    $candidates[] = ['expires_at' => $expiresAt, 'source' => 'prosanet'];
                }
            }
        }

        if ($approved !== []) {
            $equivalentIds = $this->catalog->equivalentProsanetIds($course->prosanet_id);
            foreach ($approved as $document) {
                $covers = $isPolicy
                    ? $document['kind'] === HabilitationDocumentKind::Policy
                    : in_array((int) ($document['data']['course_prosanet_id'] ?? 0), $equivalentIds, true);
                if ($covers) {
                    $expiresAt = $document['data']['expires_at'] ?? null;
                    $candidates[] = ['expires_at' => filled($expiresAt) ? Carbon::parse($expiresAt)->toDateString() : null, 'source' => 'platform'];
                }
            }
        }

        // Prioridad: vigente con fecha (la más lejana), luego sin vencimiento registrado y por último vencido (el más reciente).
        $best = null;
        $bestKey = '';
        foreach ($candidates as $candidate) {
            $key = match (true) {
                $candidate['expires_at'] === null => '2',
                $candidate['expires_at'] >= $dates['today'] => '3'.$candidate['expires_at'],
                default => '1'.$candidate['expires_at'],
            };
            if ($best === null || strcmp($key, $bestKey) > 0) {
                $best = $candidate;
                $bestKey = $key;
            }
        }

        return [
            'course_prosanet_id' => $course->prosanet_id,
            'course_name' => $course->name,
            'status' => $this->statusOf($best, $dates),
            'expires_at' => $best['expires_at'] ?? null,
            'source' => $best['source'] ?? null,
        ];
    }

    /**
     * Cursos obligatorios del perfil ordenados por id de ProSanet, calculados una vez por perfil.
     *
     * @return list<HabilitationCourseType>
     */
    private function sortedCourses(HabilitationRequirementProfile $profile): array
    {
        return $this->sortedCourses[$profile->id] ??= $profile->courseTypes->sortBy('prosanet_id')->values()->all();
    }

    /**
     * Vencimiento reducido a lo que usa el cálculo, con la fecha como texto (null si ProSanet no registra vencimiento).
     *
     * @return array{course_type_id: ?int, is_policy: bool, expires_at: ?string}
     */
    private function lightExpiration(object $expiration): array
    {
        $kind = $expiration->kind instanceof HabilitationDocumentKind ? $expiration->kind->value : $expiration->kind;
        $expiresAt = $expiration->expires_at instanceof CarbonInterface ? $expiration->expires_at->toDateString() : ($expiration->expires_at ? substr((string) $expiration->expires_at, 0, 10) : null);

        return [
            'course_type_id' => $expiration->habilitation_course_type_id !== null ? (int) $expiration->habilitation_course_type_id : null,
            'is_policy' => $kind === HabilitationDocumentKind::Policy->value,
            'expires_at' => (bool) $expiration->has_registered_expiration ? $expiresAt : null,
        ];
    }

    /**
     * Ids de los tipos de curso que cumplen el requisito (el curso y sus equivalentes), calculados una vez por curso.
     *
     * @return list<int>
     */
    private function equivalentCourseTypeIds(HabilitationCourseType $course): array
    {
        return $this->equivalentCourseTypeIds[$course->id] ??= $this->catalog->courseTypes()
            ->whereIn('prosanet_id', $this->catalog->equivalentProsanetIds($course->prosanet_id))
            ->pluck('id')
            ->push($course->id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array{expires_at: ?string, source: string}|null  $candidate
     * @param  array{today: string, expiring: string}  $dates
     */
    private function statusOf(?array $candidate, array $dates): string
    {
        return match (true) {
            $candidate === null => self::STATUS_MISSING,
            $candidate['expires_at'] === null => self::STATUS_NO_EXPIRATION,
            $candidate['expires_at'] < $dates['today'] => self::STATUS_EXPIRED,
            $candidate['expires_at'] <= $dates['expiring'] => self::STATUS_EXPIRING,
            default => self::STATUS_VALID,
        };
    }
}
