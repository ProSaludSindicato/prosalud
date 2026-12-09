<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Models\ConvenioEmailTracking;
use App\Models\ConvenioTrackingActivity;
use App\Models\RequestStatusLog;
use Illuminate\Support\Facades\DB;

class ImprovementAreasSection extends AbstractSection
{
    public function key(): string
    {
        return 'improvement_areas';
    }

    protected function build(array $results): array
    {
        $signals = [
            $this->signal('Solicitudes abiertas con más de 30 días', data_get($results, 'requests.open_backlog.older_than_30_days'), 'Solicitudes', 'Revisar la asignación de solicitudes por funcionario y alertas de vencimiento.'),
            $this->signal('Tasa de rechazo de solicitudes (%)', data_get($results, 'requests.rejection_rate'), 'Solicitudes', 'Ver los motivos de rechazo más frecuentes: pueden indicar formularios poco claros.'),
            $this->signal('Mediana de gestión de solicitudes (horas)', data_get($results, 'requests.processing_time.median_hours'), 'Solicitudes', 'Comparar por tipo de solicitud para priorizar automatizaciones.'),
            $this->signal('Convenios con error de envío de correo', data_get($results, 'convenios.totals.email_failed'), 'Convenios', 'Validar correos de afiliados antes del envío masivo.'),
            $this->signal('Convenios enviados sin firma del afiliado', $this->unsigned($results), 'Convenios', 'Recordatorios automáticos a quienes no han firmado.'),
            $this->signal('Convenios rechazados por el afiliado', data_get($results, 'convenios.totals.rejected'), 'Convenios', 'Ver los motivos de rechazo para corregir datos o plantillas.'),
            $this->signal('Errores actuales de firma del presidente', $this->presidentSignErrors(), 'Convenios', 'Monitorear el servicio de firma automática (auto-sign).'),
            $this->signal('Calificaciones bajas (1-2) en la firma de convenios', data_get($results, 'convenios.satisfaction.low_scores'), 'Convenios', 'Revisar la experiencia del visor de firma en celular.'),
            $this->signal('Respuestas del chatbot marcadas como no útiles', data_get($results, 'chatbot.feedback.dislike'), 'Chatbot', 'Usar los ejemplos de chatbot_disliked_samples.csv para mejorar la base de conocimiento.'),
            $this->signal('Trabajos en cola fallidos (últimos 14 días)', $this->failedJobs(), 'Operación', 'Configurar alertas cuando falle un trabajo en cola.'),
            $this->signal('Funcionarios activos sin acciones registradas', $this->inactiveStaff($results), 'Adopción', 'Acompañamiento o capacitación a quienes no usan el panel.'),
        ];

        return [
            'available' => true,
            'signals' => array_values(array_filter($signals, fn (array $signal): bool => $signal['value'] !== null)),
            'failed_jobs_by_class' => $this->failedJobsByClass(),
            'data_limitations' => $this->dataLimitations(),
        ];
    }

    /**
     * @return array{indicator: string, value: int|float|null, module: string, suggestion: string}
     */
    private function signal(string $indicator, mixed $value, string $module, string $suggestion): array
    {
        return [
            'indicator' => $indicator,
            'value' => is_numeric($value) ? $value + 0 : null,
            'module' => $module,
            'suggestion' => $suggestion,
        ];
    }

    /**
     * @param  array<string, mixed>  $results
     */
    private function unsigned(array $results): ?int
    {
        $sent = data_get($results, 'convenios.totals.sent');
        $signed = data_get($results, 'convenios.totals.signed_by_affiliate');

        return is_numeric($sent) && is_numeric($signed) ? max(0, (int) $sent - (int) $signed) : null;
    }

    private function presidentSignErrors(): ?int
    {
        return $this->hasTables('convenio_email_tracking')
            ? ConvenioEmailTracking::query()->real()->where('signing_estado', ConvenioEmailTracking::SIGNING_ERROR_FIRMA_PRESIDENTE)->count()
            : null;
    }

    private function failedJobs(): ?int
    {
        return $this->hasTables('failed_jobs') ? DB::table('failed_jobs')->count() : null;
    }

    /**
     * @return array<string, int>
     */
    private function failedJobsByClass(): array
    {
        if (! $this->hasTables('failed_jobs')) {
            return [];
        }

        $counts = [];
        foreach (DB::table('failed_jobs')->select('payload')->cursor() as $job) {
            $name = json_decode((string) $job->payload, true)['displayName'] ?? '(desconocido)';
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }

        arsort($counts);

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $results
     */
    private function inactiveStaff(array $results): ?int
    {
        $active = data_get($results, 'staff.users_active');
        $withActivity = data_get($results, 'staff.staff_with_activity');

        return is_numeric($active) && is_numeric($withActivity) ? max(0, (int) $active - (int) $withActivity) : null;
    }

    /**
     * Qué no se puede medir o desde cuándo hay datos, para leer el reporte con cuidado.
     *
     * @return list<string>
     */
    private function dataLimitations(): array
    {
        $limitations = [
            'No existe historial de inicios de sesión del panel: los tokens se eliminan al cerrar sesión y una semana después de vencer.',
            'Las solicitudes (request_forms) se reiniciaron en octubre de 2025: no hay registros anteriores.',
            'Los eventos de Comfenalco se recrearon en diciembre de 2025: no hay registros anteriores.',
            'Los eventos de la galería de bienestar no guardan fecha de creación; se fechan por la fecha del evento.',
            'Los trabajos en cola fallidos se borran a los 14 días; solo se ve la ventana reciente.',
            'Los correos distintos a convenios (respuestas, recordatorios, invitaciones) no dejan registro propio en la base de datos.',
            'Los afiliados viven en ProSaNet: los afiliados únicos se calculan por número de documento en cada módulo.',
            'El uso del portal público (visitas) está en Google Analytics, no en esta base de datos.',
            'Habilitación (cursos y pólizas) aún no está en producción y no se incluye.',
        ];

        $since = [
            'Historial de cambios de estado de solicitudes' => $this->hasTables('request_status_logs') ? RequestStatusLog::query()->min('created_at') : null,
            'Trazabilidad de gestión de convenios por usuario' => $this->hasTables('convenio_tracking_activities') ? ConvenioTrackingActivity::query()->min('created_at') : null,
        ];

        foreach ($since as $label => $date) {
            $limitations[] = $date
                ? "{$label}: disponible desde {$date}."
                : "{$label}: sin registros todavía.";
        }

        return $limitations;
    }
}
