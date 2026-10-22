<?php

namespace App\Http\Controllers\Habilitation;

use App\Enums\HabilitationDocumentKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\Habilitation\StoreHabilitationDocumentRequest;
use App\Http\Resources\Habilitation\HabilitationPublicDocumentResource;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationDocument;
use App\Models\HabilitationInsurer;
use App\Services\Habilitation\HabilitationAffiliateProfileService;
use App\Services\Habilitation\HabilitationDocumentService;
use App\Services\VoterSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoints públicos para que el afiliado cargue y consulte sus documentos de habilitación.
 *
 * La identidad se toma del token emitido por /api/afiliados/authenticate-for-data-update.
 */
class HabilitationPublicController extends Controller
{
    public function __construct(
        private VoterSessionService $voterSessionService,
        private HabilitationDocumentService $documentService,
        private HabilitationAffiliateProfileService $profileService,
    ) {}

    public function catalog(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'course_types' => HabilitationCourseType::query()->active()->orderBy('name')->get(['id', 'name', 'code', 'has_expiration']),
                'insurers' => HabilitationInsurer::query()->active()->orderBy('name')->get(['id', 'name']),
                'max_file_size_kb' => config('habilitation.max_file_size_kb'),
                'max_files_per_upload' => config('habilitation.max_files_per_upload'),
            ],
        ]);
    }

    public function myDocuments(Request $request): JsonResponse
    {
        $session = $this->affiliateSession($request);

        if ($session === null) {
            return $this->sessionExpired();
        }

        $documents = HabilitationDocument::query()
            ->where('document_number', $session['document_number'])
            ->latest('id')
            ->limit(50)
            ->get();

        return response()->json([
            'success' => true,
            'data' => HabilitationPublicDocumentResource::collection($documents),
        ]);
    }

    public function store(StoreHabilitationDocumentRequest $request): JsonResponse
    {
        $session = $this->affiliateSession($request);

        if ($session === null) {
            return $this->sessionExpired();
        }

        $affiliate = [
            'document_type' => $session['document_type'],
            'document_number' => $session['document_number'],
            'full_name' => $request->validated('full_name'),
            'email' => $request->validated('email'),
            'process' => $this->profileService->resolveProcess($session['document_type'], $session['document_number']),
        ];

        $kind = HabilitationDocumentKind::from($request->validated('kind'));

        $documents = collect($request->file('files'))
            ->map(fn ($file) => $this->documentService->store($affiliate, $kind, $file));

        return response()->json([
            'success' => true,
            'message' => $documents->count() === 1
                ? 'Recibimos tu documento. Te informaremos por correo el resultado de la revisión.'
                : "Recibimos tus {$documents->count()} documentos. Te informaremos por correo el resultado de la revisión.",
            'data' => HabilitationPublicDocumentResource::collection($documents),
        ], 201);
    }

    /**
     * @return array{document_type: string, document_number: string, hospital: string, name: string, scope: string}|null
     */
    private function affiliateSession(Request $request): ?array
    {
        return $this->voterSessionService->verify(
            $request->header(VoterSessionService::HEADER),
            $this->voterSessionService->affiliateDataUpdateScope(),
        );
    }

    private function sessionExpired(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Tu sesión expiró. Valida nuevamente tu documento para continuar.',
            'error_code' => 'AFFILIATE_SESSION_INVALID',
        ], 401);
    }
}
