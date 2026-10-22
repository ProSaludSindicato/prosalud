<?php

namespace App\Http\Controllers\Habilitation;

use App\Http\Controllers\Controller;
use App\Http\Resources\Habilitation\HabilitationExportBatchResource;
use App\Models\HabilitationExportBatch;
use App\Services\Habilitation\HabilitationExcelExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HabilitationExportController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $batches = HabilitationExportBatch::query()->with('user:id,name')->latest('id')->paginate(20);

        return HabilitationExportBatchResource::collection($batches)->additional(['success' => true]);
    }

    public function store(Request $request, HabilitationExcelExportService $exportService): JsonResponse
    {
        $batch = $exportService->exportApproved($request->user());

        if ($batch === null) {
            return response()->json([
                'success' => false,
                'message' => 'No hay documentos aprobados pendientes de exportar.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Se exportaron {$batch->documents_count} documentos.",
            'data' => new HabilitationExportBatchResource($batch->load('user:id,name')),
        ], 201);
    }

    public function download(HabilitationExportBatch $batch): StreamedResponse|JsonResponse
    {
        $disk = Storage::disk($batch->disk);

        if (! $disk->exists($batch->path)) {
            return response()->json(['success' => false, 'message' => 'El archivo del lote no se encuentra disponible.'], 404);
        }

        return $disk->download($batch->path, basename($batch->path));
    }
}
