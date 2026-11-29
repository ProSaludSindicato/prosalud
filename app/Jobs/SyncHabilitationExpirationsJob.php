<?php

namespace App\Jobs;

use App\Services\Habilitation\HabilitationFullSyncService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sincronización completa con ProSanet solicitada manualmente desde el panel.
 */
class SyncHabilitationExpirationsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public int $uniqueFor = 1800;

    public function __construct(public string $requestedBy) {}

    public function handle(HabilitationFullSyncService $fullSync): void
    {
        $fullSync->run(HabilitationFullSyncService::TRIGGER_MANUAL, $this->requestedBy);
    }
}
