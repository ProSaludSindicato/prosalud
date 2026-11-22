<?php

namespace App\Services\Habilitation;

use App\Contracts\HabilitationDocumentExtractor;
use App\Enums\HabilitationDocumentKind;
use App\Enums\HabilitationDocumentStatus;
use App\Enums\HabilitationExtractionStatus;
use App\Exceptions\HabilitationExtractionException;
use App\Jobs\ProcessHabilitationDocumentJob;
use App\Mail\HabilitationDocumentReceived;
use App\Mail\HabilitationDocumentReviewed;
use App\Models\HabilitationDocument;
use App\Models\HabilitationDocumentLog;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class HabilitationDocumentService
{
    public function __construct(
        private HabilitationDocumentExtractor $extractor,
        private HabilitationValidationService $validationService,
        private HabilitationAffiliateSyncService $affiliateSync,
    ) {}

    /**
     * Registra un documento cargado por el afiliado y lo envía a procesamiento.
     *
     * @param  array{document_type: string, document_number: string, full_name: ?string, email: ?string, process: ?string, hospital?: ?string}  $affiliate
     */
    public function store(array $affiliate, HabilitationDocumentKind $kind, UploadedFile $file): HabilitationDocument
    {
        $disk = config('habilitation.storage_disk');
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $path = $file->storeAs('habilitation/'.now()->format('Y/m'), Str::uuid()->toString().'.'.$extension, $disk);

        $document = DB::transaction(function () use ($affiliate, $kind, $file, $disk, $path) {
            $document = HabilitationDocument::query()->create([
                ...$affiliate,
                'kind' => $kind,
                'file_disk' => $disk,
                'file_path' => $path,
                'file_original_name' => Str::limit($file->getClientOriginalName(), 250, ''),
                'file_mime' => $file->getMimeType() ?? 'application/octet-stream',
                'file_size' => $file->getSize(),
                'status' => HabilitationDocumentStatus::Received,
                'extraction_status' => HabilitationExtractionStatus::Pending,
            ]);

            $this->log($document, 'uploaded', null, HabilitationDocumentStatus::Received);

            return $document;
        });

        if (filled($document->email)) {
            Mail::to($document->email)->queue(new HabilitationDocumentReceived($document));
        }

        ProcessHabilitationDocumentJob::dispatch($document->id);

        return $document;
    }

    /**
     * Extrae y valida los datos del documento y lo deja prevalidado o pendiente de revisión.
     */
    public function process(HabilitationDocument $document): HabilitationDocument
    {
        if (in_array($document->status, [HabilitationDocumentStatus::Approved, HabilitationDocumentStatus::Rejected], true)) {
            return $document;
        }

        $this->transition($document, HabilitationDocumentStatus::Processing, 'processing_started');

        // Trae de ProSanet los cursos vigentes del afiliado para que el checklist no los dé por faltantes.
        $this->affiliateSync->ensureFresh($document->document_number);

        try {
            $data = $this->validationService->enrich($document, $this->validationService->resolveExtractedCourse($document, $this->extractor->extract($document)));
        } catch (HabilitationExtractionException $exception) {
            Log::warning('Falló la extracción del documento de habilitación', [
                'document_id' => $document->id,
                'error' => $exception->getMessage(),
            ]);

            $document->update([
                'extraction_status' => HabilitationExtractionStatus::Failed,
                'validation_issues' => [['code' => 'extraction_failed', 'message' => 'No fue posible extraer los datos automáticamente; deben registrarse manualmente.']],
            ]);

            return $this->transition($document, HabilitationDocumentStatus::NeedsReview, 'extraction_failed', notes: $exception->getMessage());
        }

        $issues = $this->validationService->validate($document, $data);

        $document->update([
            'extraction_status' => HabilitationExtractionStatus::Completed,
            'extracted_data' => $data,
            'validation_issues' => $issues,
        ]);

        return $this->transition(
            $document,
            $issues === [] ? HabilitationDocumentStatus::PreValidated : HabilitationDocumentStatus::NeedsReview,
            'validated',
            meta: ['issues' => array_column($issues, 'code')],
        );
    }

    /**
     * Guarda los datos corregidos por Talento Humano y vuelve a validarlos.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateReviewedData(HabilitationDocument $document, array $data, User $user): HabilitationDocument
    {
        $data = $this->validationService->enrich($document, $data);
        $issues = $this->validationService->validate($document, $data);

        $document->update([
            'reviewed_data' => $data,
            'validation_issues' => $issues,
        ]);

        return $this->transition(
            $document,
            $issues === [] ? HabilitationDocumentStatus::PreValidated : HabilitationDocumentStatus::NeedsReview,
            'data_corrected',
            $user,
            meta: ['issues' => array_column($issues, 'code')],
        );
    }

    public function approve(HabilitationDocument $document, User $user, ?string $notes = null): HabilitationDocument
    {
        $document->update(['reviewed_by' => $user->id, 'reviewed_at' => now(), 'rejection_reason' => null]);
        $this->transition($document, HabilitationDocumentStatus::Approved, 'approved', $user, $notes);
        $this->notifyReview($document);

        return $document;
    }

    public function reject(HabilitationDocument $document, User $user, string $reason): HabilitationDocument
    {
        $document->update(['reviewed_by' => $user->id, 'reviewed_at' => now(), 'rejection_reason' => $reason]);
        $this->transition($document, HabilitationDocumentStatus::Rejected, 'rejected', $user, $reason);
        $this->notifyReview($document);

        return $document;
    }

    /**
     * Vuelve a ejecutar la extracción automática (por ejemplo, tras un fallo del servicio de IA).
     */
    public function reprocess(HabilitationDocument $document, User $user): void
    {
        $document->update(['extraction_status' => HabilitationExtractionStatus::Pending]);
        $this->transition($document, HabilitationDocumentStatus::Received, 'reprocess_requested', $user);

        ProcessHabilitationDocumentJob::dispatch($document->id);
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    public function transition(
        HabilitationDocument $document,
        HabilitationDocumentStatus $status,
        string $action,
        ?User $user = null,
        ?string $notes = null,
        ?array $meta = null,
    ): HabilitationDocument {
        $from = $document->status;
        $document->update(['status' => $status]);
        $this->log($document, $action, $from, $status, $user, $notes, $meta);

        return $document;
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    public function log(
        HabilitationDocument $document,
        string $action,
        ?HabilitationDocumentStatus $from = null,
        ?HabilitationDocumentStatus $to = null,
        ?User $user = null,
        ?string $notes = null,
        ?array $meta = null,
    ): HabilitationDocumentLog {
        return $document->logs()->create([
            'action' => $action,
            'from_status' => $from?->value,
            'to_status' => $to?->value,
            'user_id' => $user?->id,
            'notes' => $notes,
            'meta' => $meta,
        ]);
    }

    private function notifyReview(HabilitationDocument $document): void
    {
        if (filled($document->email)) {
            Mail::to($document->email)->queue(new HabilitationDocumentReviewed($document));
        }
    }
}
