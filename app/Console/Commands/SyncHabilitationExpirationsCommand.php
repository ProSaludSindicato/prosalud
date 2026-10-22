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
    protected $description = 'Sincroniza los vencimientos de cursos y pólizas de los afiliados desde la fuente configurada';

    public function handle(HabilitationReminderService $service): int
    {
        $result = $service->syncExpirations();

        $this->info("Vencimientos sincronizados: {$result['synced']}. Eliminados: {$result['removed']}.");

        return self::SUCCESS;
    }
}
