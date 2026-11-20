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
use App\Models\HabilitationDocument;
use App\Services\Habilitation\HabilitationDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HabilitationDocumentController extends Controller
{
    public function __construct(private HabilitationDocumentService $documentService) {}

    public function index(ListHabilitationDocumentsRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        $documents = HabilitationDocument::query()
            ->with('reviewer:id,name')
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['kind'] ?? null, fn ($query, $kind) => $query->where('kind', $kind))
            ->when(isset($filters['exported']), fn ($query) => $request->boolean('exported') ? $query->whereNotNull('exported_at') : $query->whereNull('exported_at'))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('created_at', '<=', $to))
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(fn ($inner) => $inner
                ->where('document_number', 'like', "%{$search}%")
                ->orWhere('full_name', 'like', '%'.mb_strtoupper($search).'%')
                ->orWhere('full_name', 'like', "%{$search}%")))
            ->latest('id')
            ->paginate($filters['per_page'] ?? 20);

        return HabilitationDocumentResource::collection($documents)->additional([
            'success' => true,
            'summary' => HabilitationDocument::query()
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status'),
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

    private function notReviewable(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'El documento no está en un estado que permita esta acción.',
        ], 409);
    }
}
