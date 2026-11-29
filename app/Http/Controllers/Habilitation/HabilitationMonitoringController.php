<?php

namespace App\Http\Controllers\Habilitation;

use App\Http\Controllers\Controller;
use App\Http\Requests\Habilitation\ListHabilitationExpirationsRequest;
use App\Http\Resources\Habilitation\HabilitationExpirationResource;
use App\Http\Resources\Habilitation\HabilitationReminderLogResource;
use App\Jobs\SyncHabilitationExpirationsJob;
use App\Models\HabilitationAffiliateSnapshot;
use App\Models\HabilitationExpiration;
use App\Models\HabilitationReminderLog;
use App\Services\Habilitation\HabilitationAffiliateSyncService;
use App\Services\Habilitation\HabilitationFullSyncService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class HabilitationMonitoringController extends Controller
{
    public function __construct(
        private HabilitationAffiliateSyncService $affiliateSync,
        private HabilitationFullSyncService $fullSync,
    ) {}

    public function expirations(ListHabilitationExpirationsRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();
        $prosanetLookup = $this->affiliateSync->lookupMissing($validated['search'] ?? null);

        $expirations = $this->filteredExpirations($validated)
            ->withCount('reminderLogs')
            ->orderBy('expires_at')
            ->paginate($validated['per_page'] ?? 25);

        return HabilitationExpirationResource::collection($expirations)->additional(['success' => true, 'prosanet_lookup' => $prosanetLookup]);
    }

    /**
     * Vencimientos agrupados por afiliado, del más urgente al menos urgente.
     */
    public function groups(ListHabilitationExpirationsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $prosanetLookup = $this->affiliateSync->lookupMissing($validated['search'] ?? null);
        $today = today()->toDateString();

        $groups = $this->filteredExpirations($validated)
            ->select('document_number')
            ->selectRaw('min(case when has_registered_expiration = 1 and expires_at >= ? then expires_at end) as next_expires_at', [$today])
            ->selectRaw('min(expires_at) as first_expires_at')
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when has_registered_expiration = 1 and expires_at < ? then 1 else 0 end) as expired_count', [$today])
            ->groupBy('document_number')
            ->orderByRaw('case when sum(case when has_registered_expiration = 1 and expires_at < ? then 1 else 0 end) > 0 then 0 else 1 end', [$today])
            ->orderBy('first_expires_at')
            ->orderBy('document_number')
            ->paginate($validated['per_page'] ?? 20);

        $documentNumbers = $groups->getCollection()->pluck('document_number');
        $items = $this->filteredExpirations($validated)
            ->withCount('reminderLogs')
            ->whereIn('document_number', $documentNumbers)
            ->orderBy('expires_at')
            ->get()
            ->groupBy('document_number');
        $snapshots = HabilitationAffiliateSnapshot::query()->whereIn('document_number', $documentNumbers)->get()->keyBy('document_number');

        return response()->json([
            'success' => true,
            'data' => $groups->getCollection()->map(function ($group) use ($items, $snapshots) {
                $affiliateItems = $items->get($group->document_number, collect());
                $first = $affiliateItems->first();
                $snapshot = $snapshots->get($group->document_number);

                return [
                    'document_type' => $first?->document_type,
                    'document_number' => $group->document_number,
                    'full_name' => $snapshot->full_name ?? $first?->full_name,
                    'email' => $snapshot->email ?? $first?->email,
                    'hospital' => $snapshot?->hospital,
                    'process' => $snapshot?->process,
                    'total' => (int) $group->total,
                    'expired_count' => (int) $group->expired_count,
                    'next_expires_at' => $group->next_expires_at ? substr((string) $group->next_expires_at, 0, 10) : null,
                    'reminders_sent' => (int) $affiliateItems->sum('reminder_logs_count'),
                    'items' => HabilitationExpirationResource::collection($affiliateItems)->resolve(),
                ];
            })->values(),
            'meta' => [
                'current_page' => $groups->currentPage(),
                'last_page' => $groups->lastPage(),
                'per_page' => $groups->perPage(),
                'total' => $groups->total(),
            ],
            'prosanet_lookup' => $prosanetLookup,
        ]);
    }

    /**
     * Los cursos que ProSanet registra sin vencimiento solo aparecen con el filtro "Todos": no vencen ni generan recordatorios.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<HabilitationExpiration>
     */
    private function filteredExpirations(array $filters): Builder
    {
        $window = $filters['window'] ?? '30';

        return HabilitationExpiration::query()
            ->ofActiveAffiliates()
            ->when($window !== 'all', fn ($query) => $query->where('has_registered_expiration', true))
            ->when($window === 'expired', fn ($query) => $query->where('expires_at', '<', today()))
            ->when(is_numeric($window), fn ($query) => $query->whereBetween('expires_at', [today(), today()->addDays((int) $window)]))
            ->when($filters['kind'] ?? null, fn ($query, $kind) => $query->where('kind', $kind))
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(fn ($inner) => $inner
                ->where('document_number', 'like', "%{$search}%")
                ->orWhere('full_name', 'like', "%{$search}%")));
    }

    public function syncStatus(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->fullSync->status()]);
    }

    /**
     * Encola una sincronización completa con ProSanet (para cuando falló la programada o se requiere actualizar ya).
     */
    public function sync(Request $request): JsonResponse
    {
        if ($this->fullSync->isInProgress()) {
            return response()->json([
                'success' => false,
                'message' => 'Ya hay una sincronización en curso.',
                'data' => $this->fullSync->status(),
            ], 409);
        }

        $requestedBy = $request->user()->name ?? $request->user()->email;
        $this->fullSync->markQueued($requestedBy);
        SyncHabilitationExpirationsJob::dispatch($requestedBy);

        return response()->json([
            'success' => true,
            'message' => 'Sincronización iniciada. Puede tardar unos minutos.',
            'data' => $this->fullSync->status(),
        ], 202);
    }

    public function reminderLogs(Request $request): AnonymousResourceCollection
    {
        $perPage = min(100, max(5, $request->integer('per_page', 20)));
        $logs = HabilitationReminderLog::query()->with('expiration')->latest('id')->paginate($perPage);

        return HabilitationReminderLogResource::collection($logs)->additional(['success' => true]);
    }
}
