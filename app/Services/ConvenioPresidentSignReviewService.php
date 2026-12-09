<?php

namespace App\Services;

use App\Models\ConvenioEmailTracking;
use App\Models\ConvenioTrackingActivity;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class ConvenioPresidentSignReviewService
{
    public function __construct(
        private ConvenioCompletedEmailService $completedEmailService,
        private ConvenioTrackingActivityRecorder $activityRecorder,
    ) {}

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function complete(
        ConvenioEmailTracking $tracking,
        int $userId,
        string $source = ConvenioTrackingActivity::SOURCE_WEB,
        array $metadata = [],
    ): void {
        if (! $tracking->isEligibleForReviewComplete()) {
            throw new InvalidArgumentException('El convenio no está pendiente de revisión o no tiene PDF final.');
        }

        $previousEstado = $tracking->signing_estado;

        $tracking->update([
            'completed_by_user_id' => $userId,
        ]);

        try {
            $this->completedEmailService->send($tracking->fresh());
        } catch (Throwable $exception) {
            $message = $exception->getMessage() ?: 'No se pudo enviar el correo al afiliado. El convenio sigue pendiente de revisión.';

            $this->activityRecorder->record(
                $tracking,
                ConvenioTrackingActivity::ACTION_COMPLETE_FAILED,
                $source,
                $userId,
                $previousEstado,
                $previousEstado,
                array_merge($metadata, ['error' => $message]),
            );

            throw new InvalidArgumentException($message);
        }

        $tracking->update([
            'signing_estado' => ConvenioEmailTracking::SIGNING_COMPLETADO,
            'completed_at' => now(),
            'completed_email_last_error' => null,
        ]);

        $this->activityRecorder->record(
            $tracking,
            ConvenioTrackingActivity::ACTION_COMPLETED,
            $source,
            $userId,
            $previousEstado,
            ConvenioEmailTracking::SIGNING_COMPLETADO,
            $metadata,
        );

        $this->refreshBatchProgress($tracking->president_sign_batch_id);
    }

    /**
     * @param  list<int>  $trackingIds
     * @return array{accepted: int, rejected: list<array{tracking_id: int, reason: string}>}
     */
    public function completeMany(array $trackingIds, int $userId): array
    {
        $rejected = [];
        $accepted = 0;
        $metadata = ['bulk_size' => count($trackingIds)];

        Log::info('[CONVENIO TRAZABILIDAD] Completado en bloque solicitado', [
            'user_id' => $userId,
            'total' => count($trackingIds),
            'tracking_ids' => $trackingIds,
            'ip' => app()->bound('request') ? app('request')->ip() : null,
        ]);

        $trackings = ConvenioEmailTracking::query()
            ->whereIn('id', $trackingIds)
            ->get()
            ->keyBy('id');

        foreach ($trackingIds as $trackingId) {
            $tracking = $trackings->get($trackingId);

            if ($tracking === null) {
                $rejected[] = [
                    'tracking_id' => $trackingId,
                    'reason' => 'Registro no encontrado.',
                ];

                continue;
            }

            try {
                $this->complete($tracking, $userId, ConvenioTrackingActivity::SOURCE_WEB_BULK, $metadata);
                $accepted++;
            } catch (InvalidArgumentException $exception) {
                $rejected[] = [
                    'tracking_id' => $trackingId,
                    'reason' => $exception->getMessage(),
                ];
            }
        }

        Log::info('[CONVENIO TRAZABILIDAD] Completado en bloque finalizado', [
            'user_id' => $userId,
            'accepted' => $accepted,
            'rejected' => count($rejected),
        ]);

        return [
            'accepted' => $accepted,
            'rejected' => $rejected,
        ];
    }

    public function markReviewError(
        ConvenioEmailTracking $tracking,
        ?string $reason = null,
        ?int $userId = null,
        string $source = ConvenioTrackingActivity::SOURCE_WEB,
    ): void {
        if (! $tracking->isEligibleForReviewError()) {
            throw new InvalidArgumentException('El convenio no está pendiente de revisión.');
        }

        $previousEstado = $tracking->signing_estado;
        $finalReason = $reason ?: 'Rechazado durante la revisión del convenio.';

        $tracking->update([
            'signing_estado' => ConvenioEmailTracking::SIGNING_ERROR_FIRMA_PRESIDENTE,
            'president_sign_last_error' => $finalReason,
        ]);

        $this->activityRecorder->record(
            $tracking,
            ConvenioTrackingActivity::ACTION_REVIEW_REJECTED,
            $source,
            $userId,
            $previousEstado,
            ConvenioEmailTracking::SIGNING_ERROR_FIRMA_PRESIDENTE,
            ['reason' => $finalReason],
        );

        $this->refreshBatchProgress($tracking->president_sign_batch_id);
    }

    /**
     * @param  list<int>  $trackingIds
     * @return array{accepted: int, rejected: list<array{tracking_id: int, reason: string}>}
     */
    public function markReviewErrorMany(array $trackingIds, ?string $reason = null, ?int $userId = null): array
    {
        $rejected = [];
        $accepted = 0;

        $trackings = ConvenioEmailTracking::query()
            ->whereIn('id', $trackingIds)
            ->get()
            ->keyBy('id');

        foreach ($trackingIds as $trackingId) {
            $tracking = $trackings->get($trackingId);

            if ($tracking === null) {
                $rejected[] = [
                    'tracking_id' => $trackingId,
                    'reason' => 'Registro no encontrado.',
                ];

                continue;
            }

            try {
                $this->markReviewError($tracking, $reason, $userId, ConvenioTrackingActivity::SOURCE_WEB_BULK);
                $accepted++;
            } catch (InvalidArgumentException $exception) {
                $rejected[] = [
                    'tracking_id' => $trackingId,
                    'reason' => $exception->getMessage(),
                ];
            }
        }

        return [
            'accepted' => $accepted,
            'rejected' => $rejected,
        ];
    }

    public function refreshBatchProgress(?int $batchId): void
    {
        if ($batchId === null) {
            return;
        }

        $batch = \App\Models\ConvenioPresidentSignBatch::query()->find($batchId);

        if ($batch !== null) {
            $batch->refreshProgressCounts();
        }
    }
}
