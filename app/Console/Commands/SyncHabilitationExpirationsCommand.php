<?php

namespace App\Console\Commands;

use App\Services\Habilitation\HabilitationFullSyncService;
use Illuminate\Console\Command;

class SyncHabilitationExpirationsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'habilitation:sync-expirations';

    /**
     * @var string
     */
    protected $description = 'Sincroniza afiliados (hospital y cargo) y vencimientos de cursos y pólizas desde la fuente configurada';

    public function handle(HabilitationFullSyncService $fullSync): int
    {
        if ($fullSync->isInProgress()) {
            $this->warn('Ya hay una sincronización en curso.');

            return self::SUCCESS;
        }

        $result = $fullSync->run(HabilitationFullSyncService::TRIGGER_SCHEDULED);

        $this->info("Afiliados sincronizados: {$result['affiliates']}. Vencimientos: {$result['synced']}. Eliminados: {$result['removed']}.");

        return self::SUCCESS;
    }
}
