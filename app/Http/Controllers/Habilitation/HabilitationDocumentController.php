<?php

namespace App\Http\Controllers\Habilitation;

use App\Enums\HabilitationDocumentKind;
use App\Enums\HabilitationDocumentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Habilitation\ApproveHabilitationDocumentRequest;
use App\Http\Requests\Habilitation\ListHabilitationDocumentsRequest;
use App\Http\Requests\Habilitation\RejectHabilitationDocumentRequest;
use App\Http\Requests\Habilitation\UpdateHabilitationDocumentRequest;
use App\Http\Resources\Habilitation\HabilitationDocumentResource;
use App\Models\HabilitationAffiliateSnapshot;
use App\Models\HabilitationDocument;
use App\Services\Habilitation\HabilitationAffiliateSyncService;
use App\Services\Habilitation\HabilitationComplianceService;
use App\Services\Habilitation\HabilitationDocumentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HabilitationDocumentController extends Controller
{
    public function __construct(
        private HabilitationDocumentService $documentService,
        private HabilitationComplianceService $complianceService,
        private HabilitationAffiliateSyncService $affiliateSync,
    ) {}

    public function index(ListHabilitationDocumentsRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        $documents = $this->filteredQuery($filters)
            ->with('reviewer:id,name')
            ->latest('id')
            ->paginate($filters['per_page'] ?? 20);

        return HabilitationDocumentResource::collection($documents)->additional([
            'success' => true,
            'summary' => $this->statusSummary(),
        ]);
    }

    /**
     * Documentos agrupados por afiliado: una fila por afiliado con los documentos que cumplen los filtros, ordenados por el envío más reciente.
     */
    public function groups(ListHabilitationDocumentsRequest $request): JsonResponse
    {
        $filters = $request->validated();

        $groups = $this->filteredQuery($filters)
            ->select('document_number')
            ->selectRaw('max(id) as latest_id, count(*) as total, max(created_at) as last_received_at')
            ->groupBy('document_number')
            ->orderByDesc('latest_id')
            ->paginate($filters['per_page'] ?? 20);

        $documentsByAffiliate = $this->filteredQuery($filters)
            ->with('reviewer:id,name')
            ->whereIn('document_number', $groups->pluck('document_number'))
            ->latest('id')
            ->get()
            ->groupBy('document_number');

        $pageDocumentNumbers = $groups->pluck('document_number');
        $allDocumentsByAffiliate = HabilitationDocument::query()->whereIn('document_number', $pageDocumentNumbers)->get()->groupBy('document_number');
        $snapshots = HabilitationAffiliateSnapshot::query()->whereIn('document_number', $pageDocumentNumbers)->get()->keyBy('document_number');

        $data = $groups->getCollection()->map(function (HabilitationDocument $group) use ($documentsByAffiliate, $allDocumentsByAffiliate, $snapshots) {
            $documents = $documentsByAffiliate->get($group->document_number, collect());
            $latest = $documents->first();
            $checklist = $this->complianceService->checklistFor(
                $group->document_number,
                $allDocumentsByAffiliate->get($group->document_number, collect()),
                $snapshots->get($group->document_number),
            );

            return [
                'document_type' => $latest?->document_type,
                'document_number' => $group->document_number,
                'full_name' => $latest?->full_name,
                'process' => $latest?->process,
                'hospital' => $latest?->hospital,
                'total' => (int) $group->total,
                'last_received_at' => $latest?->created_at?->toIso8601String(),
                'status_counts' => $documents->countBy(fn (HabilitationDocument $document) => $document->status->value),
                'checklist' => [
                    'profile' => $checklist['profile'],
                    'required' => $checklist['required'],
                    'compliant' => $checklist['compliant'],
                    'in_review' => $checklist['in_review'],
                    'missing' => $checklist['missing'],
                    'prosanet_synced_at' => $checklist['prosanet_synced_at'],
                ],
                'documents' => HabilitationDocumentResource::collection($documents)->resolve(),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => [
                'current_page' => $groups->currentPage(),
                'last_page' => $groups->lastPage(),
                'per_page' => $groups->perPage(),
                'total' => $groups->total(),
            ],
            'summary' => $this->statusSummary(),
        ]);
    }

    /**
     * Expediente del afiliado para la revisión: todos sus documentos y el checklist de requisitos de su cargo.
     */
    public function affiliate(string $documentNumber): JsonResponse
    {
        $documents = HabilitationDocument::query()
            ->with('reviewer:id,name')
            ->where('document_number', $documentNumber)
            ->latest('id')
            ->get();

        if ($documents->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'El afiliado no tiene documentos cargados.'], 404);
        }

        $latest = $documents->first();
        $prosanet = $this->affiliateSync->ensureFresh($documentNumber);

        return response()->json([
            'success' => true,
            'data' => [
                'document_type' => $latest->document_type,
                'document_number' => $documentNumber,
                'full_name' => $latest->full_name,
                'process' => $latest->process,
                'hospital' => $latest->hospital,
                'prosanet' => $prosanet,
                'checklist' => $this->complianceService->checklistFor($documentNumber, $documents),
                'documents' => HabilitationDocumentResource::collection($documents)->resolve(),
            ],
        ]);
    }

    public function show(HabilitationDocument $document): JsonResponse
    {
        $document->load(['reviewer:id,name', 'logs.user:id,name']);

        return response()->json(['success' => true, 'data' => new HabilitationDocumentResource($document)]);
    }

    public function file(HabilitationDocument $document): StreamedResponse|JsonResponse
    {
        $disk = Storage::disk($document->file_disk);

        if (! $disk->exists($document->file_path)) {
            return response()->json(['success' => false, 'message' => 'El archivo no se encuentra disponible.'], 404);
        }

        return $disk->response($document->file_path, $document->file_original_name, [
            'Content-Type' => $document->file_mime,
            'Cache-Control' => 'private, no-store',
        ], 'inline');
    }

    public function update(UpdateHabilitationDocumentRequest $request, HabilitationDocument $document): JsonResponse
    {
        if (! $document->status->isReviewable()) {
            return $this->notReviewable();
        }

        $document = $this->documentService->updateReviewedData($document, $request->documentData(), $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Datos actualizados y validados nuevamente.',
            'data' => new HabilitationDocumentResource($document->load(['reviewer:id,name', 'logs.user:id,name'])),
        ]);
    }

    public function approve(ApproveHabilitationDocumentRequest $request, HabilitationDocument $document): JsonResponse
    {
        if (! $document->status->isReviewable()) {
            return $this->notReviewable();
        }

        if ($document->kind === HabilitationDocumentKind::Course && blank($document->effectiveData()['course_prosanet_id'] ?? null)) {
            return response()->json([
                'success' => false,
                'message' => 'Selecciona el curso del catálogo de ProSanet antes de aprobar; es necesario para la exportación.',
            ], 422);
        }

        $this->documentService->approve($document, $request->user(), $request->validated('notes'));

        return response()->json([
            'success' => true,
            'message' => 'Documento aprobado. Se notificó al afiliado.',
            'data' => new HabilitationDocumentResource($document->load(['reviewer:id,name', 'logs.user:id,name'])),
        ]);
    }

    public function reject(RejectHabilitationDocumentRequest $request, HabilitationDocument $document): JsonResponse
    {
        if (! $document->status->isReviewable()) {
            return $this->notReviewable();
        }

        $this->documentService->reject($document, $request->user(), $request->validated('reason'));

        return response()->json([
            'success' => true,
            'message' => 'Documento rechazado. Se notificó al afiliado.',
            'data' => new HabilitationDocumentResource($document->load(['reviewer:id,name', 'logs.user:id,name'])),
        ]);
    }

    public function reprocess(HabilitationDocument $document): JsonResponse
    {
        if (in_array($document->status, [HabilitationDocumentStatus::Approved, HabilitationDocumentStatus::Rejected], true)) {
            return $this->notReviewable();
        }

        $this->documentService->reprocess($document, request()->user());

        return response()->json([
            'success' => true,
            'message' => 'El documento se envió nuevamente a extracción automática.',
            'data' => new HabilitationDocumentResource($document->refresh()->load(['reviewer:id,name', 'logs.user:id,name'])),
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<HabilitationDocument>
     */
    private function filteredQuery(array $filters): Builder
    {
        return HabilitationDocument::query()
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['kind'] ?? null, fn ($query, $kind) => $query->where('kind', $kind))
            ->when(isset($filters['exported']), fn ($query) => filter_var($filters['exported'], FILTER_VALIDATE_BOOLEAN) ? $query->whereNotNull('exported_at') : $query->whereNull('exported_at'))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('created_at', '<=', $to))
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(fn ($inner) => $inner
                ->where('document_number', 'like', "%{$search}%")
                ->orWhere('full_name', 'like', '%'.mb_strtoupper($search).'%')
                ->orWhere('full_name', 'like', "%{$search}%")));
    }

    /**
     * @return Collection<string, int>
     */
    private function statusSummary(): Collection
    {
        return HabilitationDocument::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
    }

    private function notReviewable(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'El documento no está en un estado que permita esta acción.',
        ], 409);
    }
}
