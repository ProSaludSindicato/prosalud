<?php

namespace App\Console\Commands;

use App\Services\Habilitation\HabilitationReminderService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendHabilitationMissingRemindersCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'habilitation:send-missing-reminders
                            {--date= : Fecha de referencia (YYYY-MM-DD)}
                            {--dry-run : Calcula los envíos sin enviar correos}';

    /**
     * @var string
     */
    protected $description = 'Envía a los afiliados el recordatorio mensual de cursos obligatorios faltantes o vencidos según su cargo';

    public function handle(HabilitationReminderService $service): int
    {
        if (config('habilitation.test_mode')) {
            $this->warn('Modo de prueba activo (HABILITATION_TEST_MODE=true): no se envían recordatorios a los afiliados.');

            return self::SUCCESS;
        }

        if (! config('habilitation.missing_reminders_enabled') && ! $this->option('dry-run')) {
            $this->warn('El recordatorio de faltantes está deshabilitado (HABILITATION_MISSING_REMINDERS_ENABLED=false). Usa --dry-run para simularlo.');

            return self::SUCCESS;
        }

        $today = $this->option('date') ? Carbon::createFromFormat('Y-m-d', $this->option('date'))->startOfDay() : today();
        $result = $service->sendMissingRequirementReminders($today, (bool) $this->option('dry-run'));

        $prefix = $this->option('dry-run') ? '[Simulación] ' : '';
        $this->info("{$prefix}Recordatorios de faltantes enviados: {$result['sent']}. Fallidos: {$result['failed']}. Omitidos: {$result['skipped']}.");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
