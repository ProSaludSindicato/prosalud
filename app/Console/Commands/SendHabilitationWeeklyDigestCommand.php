<?php

namespace App\Console\Commands;

use App\Services\Habilitation\HabilitationReminderService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendHabilitationWeeklyDigestCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'habilitation:send-weekly-digest
                            {--date= : Fecha de referencia (YYYY-MM-DD)}
                            {--dry-run : Calcula el resumen sin enviar correos}';

    /**
     * @var string
     */
    protected $description = 'Envía a Talento Humano el resumen semanal de cursos y pólizas vencidos o próximos a vencer';

    public function handle(HabilitationReminderService $service): int
    {
        $today = $this->option('date') ? Carbon::createFromFormat('Y-m-d', $this->option('date'))->startOfDay() : today();
        $result = $service->sendWeeklyDigest($today, (bool) $this->option('dry-run'));

        $this->info("Destinatarios: {$result['recipients']}. Vencidos: {$result['expired']}. Próximos a vencer: {$result['upcoming']}. Afiliados con requisitos pendientes: {$result['pending_requirements']}.");

        return self::SUCCESS;
    }
}
