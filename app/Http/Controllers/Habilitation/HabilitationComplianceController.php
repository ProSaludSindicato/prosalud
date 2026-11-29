<?php

namespace App\Http\Controllers\Habilitation;

use App\Http\Controllers\Controller;
use App\Http\Requests\Habilitation\ListHabilitationComplianceRequest;
use App\Models\HabilitationAffiliateSnapshot;
use App\Models\HabilitationHospital;
use App\Services\Habilitation\HabilitationAffiliateSyncService;
use App\Services\Habilitation\HabilitationCatalogService;
use App\Services\Habilitation\HabilitationComplianceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;

class HabilitationComplianceController extends Controller
{
    public function __construct(
        private HabilitationComplianceService $complianceService,
        private HabilitationCatalogService $catalog,
        private HabilitationAffiliateSyncService $affiliateSync,
    ) {}

    public function index(ListHabilitationComplianceRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $prosanetLookup = $this->affiliateSync->lookupMissing($filters['search'] ?? null);
        $hospital = isset($filters['hospital_id']) ? HabilitationHospital::query()->find($filters['hospital_id']) : null;

        $rows = $this->complianceService->forAll(function ($query) use ($filters) {
            if (filled($filters['search'] ?? null)) {
                $query->where(fn ($inner) => $inner
                    ->where('document_number', 'like', "%{$filters['search']}%")
                    ->orWhere('full_name', 'like', "%{$filters['search']}%"));
            }
        });

        if ($hospital) {
            $rows = $rows->filter(fn (array $row) => $this->catalog->matchHospital($row['snapshot']->hospital)?->id === $hospital->id);
        }

        $rows = $rows->map(fn (array $row) => $row + ['group' => $this->groupOf($row)]);
        $allRows = $rows;

        $rows = $rows->filter(fn (array $row) => match ($filters['status'] ?? null) {
            'pending' => $row['compliance']['pending'] > 0,
            'compliant' => $row['compliance']['profile'] !== null && $row['compliance']['pending'] === 0,
            'unmapped' => in_array($row['group'], ['unmapped_hospital', 'unmapped_process'], true),
            'union_staff' => $row['group'] === 'union_staff',
            default => true,
        })->values();

        $perPage = (int) ($filters['per_page'] ?? 20);
        $page = (int) ($filters['page'] ?? 1);
        $paginator = new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->map(fn (array $row) => $this->present($row['snapshot'], $row['compliance']) + ['group' => $row['group']])->values(),
            $rows->count(),
            $perPage,
            $page,
        );

        return response()->json([
            'success' => true,
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => [
                'with_pending' => $allRows->filter(fn (array $row) => $row['compliance']['pending'] > 0)->count(),
                'unmapped' => $allRows->whereIn('group', ['unmapped_hospital', 'unmapped_process'])->count(),
                'union_staff' => $allRows->where('group', 'union_staff')->count(),
            ],
            'prosanet_lookup' => $prosanetLookup,
        ]);
    }

    /**
     * Grupo de quienes no tienen checklist: personal del sindicato, hospital no configurado o cargo sin perfil.
     *
     * @param  array{snapshot: HabilitationAffiliateSnapshot, compliance: array<string, mixed>}  $row
     */
    private function groupOf(array $row): ?string
    {
        if ($row['compliance']['profile'] !== null) {
            return null;
        }

        return match (true) {
            $this->catalog->isUnionStaff($row['snapshot']->hospital) => 'union_staff',
            $this->catalog->matchHospital($row['snapshot']->hospital) === null => 'unmapped_hospital',
            default => 'unmapped_process',
        };
    }

    /**
     * @param  array<string, mixed>  $compliance
     * @return array<string, mixed>
     */
    public static function present(HabilitationAffiliateSnapshot $snapshot, array $compliance): array
    {
        return [
            'document_type' => $snapshot->document_type,
            'document_number' => $snapshot->document_number,
            'full_name' => $snapshot->full_name,
            'email' => $snapshot->email,
            'hospital' => $snapshot->hospital,
            'process' => $snapshot->process,
            'synced_at' => $snapshot->synced_at?->toISOString(),
            ...$compliance,
        ];
    }
}
