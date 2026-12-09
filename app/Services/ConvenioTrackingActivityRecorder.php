<?php

namespace App\Services;

use App\Models\ConvenioEmailTracking;
use App\Models\ConvenioTrackingActivity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ConvenioTrackingActivityRecorder
{
    /**
     * Registra una acción sobre un convenio en la tabla de trazabilidad y en el log.
     * Nunca interrumpe el flujo principal si el registro falla.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        ConvenioEmailTracking $tracking,
        string $action,
        string $source,
        ?int $userId = null,
        ?string $fromEstado = null,
        ?string $toEstado = null,
        array $metadata = [],
    ): void {
        $request = $this->currentRequest($source);
        $ipAddress = $request?->ip();
        $userAgent = $request?->userAgent();

        $attributes = [
            'convenio_email_tracking_id' => $tracking->id,
            'user_id' => $userId,
            'president_sign_batch_id' => $tracking->president_sign_batch_id,
            'action' => $action,
            'source' => $source,
            'from_estado' => $fromEstado,
            'to_estado' => $toEstado,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent !== null ? Str::limit($userAgent, 497) : null,
            'metadata' => $metadata === [] ? null : $metadata,
        ];

        Log::info('[CONVENIO TRAZABILIDAD] '.ConvenioTrackingActivity::actionLabel($action), [
            'tracking_id' => $tracking->id,
            'documento' => $tracking->documento,
            'action' => $action,
            'source' => $source,
            'user_id' => $userId,
            'batch_id' => $tracking->president_sign_batch_id,
            'from_estado' => $fromEstado,
            'to_estado' => $toEstado,
            'ip' => $ipAddress,
            'user_agent' => $userAgent,
            'metadata' => $metadata,
        ]);

        try {
            ConvenioTrackingActivity::query()->create($attributes);
        } catch (Throwable $exception) {
            Log::error('[CONVENIO TRAZABILIDAD] No se pudo guardar la actividad', [
                'tracking_id' => $tracking->id,
                'action' => $action,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function currentRequest(string $source): ?Request
    {
        if (! in_array($source, [ConvenioTrackingActivity::SOURCE_WEB, ConvenioTrackingActivity::SOURCE_WEB_BULK], true)) {
            return null;
        }

        if (! app()->bound('request')) {
            return null;
        }

        $request = app('request');

        return $request instanceof Request ? $request : null;
    }
}
