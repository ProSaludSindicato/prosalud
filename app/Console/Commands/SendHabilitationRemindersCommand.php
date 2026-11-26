<?php

namespace App\Console\Commands;

use App\Services\Habilitation\HabilitationReminderService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendHabilitationRemindersCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'habilitation:send-reminders
                            {--date= : Fecha de referencia (YYYY-MM-DD)}
                            {--dry-run : Calcula los envíos sin enviar correos}';

    /**
     * @var string
     */
    protected $description = 'Envía a los afiliados los recordatorios de vencimiento de cursos y pólizas (30, 15, 7, 1 y 0 días)';

    public function handle(HabilitationReminderService $service): int
    {
        if (config('habilitation.test_mode')) {
            $this->warn('Modo de prueba activo (HABILITATION_TEST_MODE=true): no se envían recordatorios a los afiliados.');

            return self::SUCCESS;
        }

        $today = $this->option('date') ? Carbon::createFromFormat('Y-m-d', $this->option('date'))->startOfDay() : today();
        $result = $service->sendDueReminders($today, (bool) $this->option('dry-run'));

        $prefix = $this->option('dry-run') ? '[Simulación] ' : '';
        $this->info("{$prefix}Recordatorios enviados: {$result['sent']}. Fallidos: {$result['failed']}. Omitidos: {$result['skipped']}.");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
