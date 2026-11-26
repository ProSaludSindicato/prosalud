<?php

namespace App\Http\Controllers\Habilitation;

use App\Enums\HabilitationDocumentKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\Habilitation\StoreHabilitationDocumentRequest;
use App\Http\Resources\Habilitation\HabilitationPublicDocumentResource;
use App\Models\HabilitationAffiliateSnapshot;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationDocument;
use App\Models\HabilitationInsurer;
use App\Services\Habilitation\HabilitationAffiliateProfileService;
use App\Services\Habilitation\HabilitationAffiliateSyncService;
use App\Services\Habilitation\HabilitationComplianceService;
use App\Services\Habilitation\HabilitationDocumentService;
use App\Services\ObfuscationService;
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
        private HabilitationComplianceService $complianceService,
        private ObfuscationService $obfuscationService,
        private HabilitationAffiliateSyncService $affiliateSync,
    ) {}

    /**
     * Indica si la funcionalidad está en modo de prueba y si quien consulta puede usarla.
     */
    public function availability(Request $request): JsonResponse
    {
        $testMode = (bool) config('habilitation.test_mode');

        return response()->json([
            'success' => true,
            'data' => [
                'test_mode' => $testMode,
                'available' => ! $testMode || $request->user() !== null,
            ],
        ]);
    }

    public function catalog(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'course_types' => HabilitationCourseType::query()->active()->orderBy('prosanet_id')->get(['id', 'prosanet_id', 'name', 'code', 'has_expiration']),
                'insurers' => HabilitationInsurer::query()->active()->orderBy('name')->get(['id', 'name']),
                'max_file_size_kb' => config('habilitation.max_file_size_kb'),
                'max_files_per_upload' => config('habilitation.max_files_per_upload'),
                'max_files_per_submission' => config('habilitation.max_files_per_submission'),
            ],
        ]);
    }

    /**
     * Datos de contacto registrados en ProSanet que se usarán para notificar al afiliado (correo enmascarado).
     */
    public function me(Request $request): JsonResponse
    {
        if ($blocked = $this->testModeRestriction($request)) {
            return $blocked;
        }

        $session = $this->affiliateSession($request);

        if ($session === null) {
            return $this->sessionExpired();
        }

        $profile = $this->profileService->resolve($session['document_type'], $session['document_number']);
        $testRecipient = $this->testRecipient($request);

        return response()->json([
            'success' => true,
            'data' => [
                'full_name' => $profile['full_name'] ?? $session['name'],
                'email_masked' => $testRecipient ?? $this->obfuscationService->obfuscateEmail($profile['email']),
                'has_email' => filled($testRecipient ?? $profile['email']),
                'test_mode' => (bool) config('habilitation.test_mode'),
            ],
        ]);
    }

    public function myDocuments(Request $request): JsonResponse
    {
        if ($blocked = $this->testModeRestriction($request)) {
            return $blocked;
        }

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
        if ($blocked = $this->testModeRestriction($request)) {
            return $blocked;
        }

        $session = $this->affiliateSession($request);

        if ($session === null) {
            return $this->sessionExpired();
        }

        $profile = $this->profileService->resolve($session['document_type'], $session['document_number']);
        $affiliate = [
            'document_type' => $session['document_type'],
            'document_number' => $session['document_number'],
            'full_name' => $profile['full_name'] ?? $session['name'],
            'email' => $this->testRecipient($request) ?? $profile['email'],
            'process' => $profile['process'],
            'hospital' => $profile['hospital'],
        ];

        $kind = HabilitationDocumentKind::from($request->validated('kind'));

        $documents = collect($request->file('files'))
            ->map(fn ($file) => $this->documentService->store($affiliate, $kind, $file));

        $received = $documents->count() === 1 ? 'Recibimos tu documento.' : "Recibimos tus {$documents->count()} documentos.";

        return response()->json([
            'success' => true,
            'message' => filled($affiliate['email'])
                ? "{$received} Te informaremos por correo el resultado de la revisión."
                : "{$received} Puedes consultar el resultado de la revisión en esta página.",
            'data' => HabilitationPublicDocumentResource::collection($documents),
        ], 201);
    }

    /**
     * Checklist de cursos obligatorios del afiliado según el hospital y el cargo de su convenio.
     */
    public function myRequirements(Request $request): JsonResponse
    {
        if ($blocked = $this->testModeRestriction($request)) {
            return $blocked;
        }

        $session = $this->affiliateSession($request);

        if ($session === null) {
            return $this->sessionExpired();
        }

        $this->affiliateSync->ensureFresh($session['document_number']);
        $snapshot = HabilitationAffiliateSnapshot::query()->where('document_number', $session['document_number'])->first();

        if (! $snapshot) {
            return response()->json(['success' => true, 'data' => null]);
        }

        $compliance = $this->complianceService->forSnapshot($snapshot);

        return response()->json([
            'success' => true,
            'data' => [
                'profile' => $compliance['profile'],
                'items' => $compliance['items'],
                'required' => $compliance['required'],
                'compliant' => $compliance['compliant'],
                'percent' => $compliance['percent'],
            ],
        ]);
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

    /**
     * En modo de prueba solo pueden usar la funcionalidad los usuarios internos con sesión en el panel.
     */
    private function testModeRestriction(Request $request): ?JsonResponse
    {
        if (! config('habilitation.test_mode') || $request->user() !== null) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'Este servicio aún no está disponible.',
            'error_code' => 'HABILITATION_NOT_AVAILABLE',
        ], 403);
    }

    /**
     * En modo de prueba los correos al afiliado se envían al usuario interno que hace la prueba.
     */
    private function testRecipient(Request $request): ?string
    {
        return config('habilitation.test_mode') ? $request->user()?->email : null;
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
