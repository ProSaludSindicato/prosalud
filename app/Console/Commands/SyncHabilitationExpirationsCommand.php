<?php

namespace App\Console\Commands;

use App\Services\Habilitation\HabilitationReminderService;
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

    public function handle(HabilitationReminderService $service): int
    {
        $result = $service->syncExpirations();

        $this->info("Afiliados sincronizados: {$result['affiliates']}. Vencimientos: {$result['synced']}. Eliminados: {$result['removed']}.");

        return self::SUCCESS;
    }
}
