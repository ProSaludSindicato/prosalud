<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Models\AssemblyAttendance;
use App\Models\CertificadoConvenioRecord;
use App\Models\ChatbotConversation;
use App\Models\ConvenioEmailTracking;
use App\Models\RequestForm;
use App\Models\SocioDemographicSurvey;
use App\Models\SstDeliveryRecord;
use App\Models\SstReturnRecord;
use App\Models\VaccinationSurvey;
use App\Models\Vote;
use App\Models\WellnessDeliveryRequest;
use Illuminate\Database\Eloquent\Builder;

class OverviewSection extends AbstractSection
{
    /**
     * Módulos que aportan al índice de actividad mensual, con su nombre visible.
     *
     * @var array<string, string>
     */
    public const MODULES = [
        'requests' => 'Solicitudes de afiliados',
        'certificates' => 'Certificados automáticos',
        'convenios' => 'Convenios y firma digital',
        'sst' => 'Dotación y EPP',
        'inventory' => 'Inventario y pedidos de hospitales',
        'wellness' => 'Bienestar (actividades y galería)',
        'wellness_deliveries' => 'Entregas de bienestar',
        'surveys' => 'Encuestas',
        'elections' => 'Elección de delegados',
        'assemblies' => 'Asambleas',
        'chatbot' => 'Chatbot',
        'content' => 'Eventos y publicidad',
    ];

    private const WEEKDAYS = [1 => 'domingo', 2 => 'lunes', 3 => 'martes', 4 => 'miércoles', 5 => 'jueves', 6 => 'viernes', 7 => 'sábado'];

    public function key(): string
    {
        return 'overview';
    }

    protected function build(array $results): array
    {
        $moduleSeries = [];
        $moduleTimeline = [];
        foreach (self::MODULES as $module => $label) {
            $series = data_get($results, "{$module}.by_month", []);
            if (! is_array($series) || $series === []) {
                continue;
            }

            $moduleSeries[$module] = $series;
            $firstMonth = collect($series)->filter(fn ($total): bool => $total > 0)->keys()->first();
            $moduleTimeline[] = [
                'module' => $module,
                'label' => $label,
                'first_active_month' => $firstMonth,
                'peak_month' => $this->peakMonth($series),
                'total_events' => array_sum($series),
            ];
        }

        usort($moduleTimeline, fn (array $a, array $b): int => strcmp((string) $a['first_active_month'], (string) $b['first_active_month']));

        $activity = $this->period->fillMonths($this->sumSeries(...array_values($moduleSeries)));
        arsort($activity);
        $topMonths = array_slice($activity, 0, 5, true);
        ksort($activity);

        return array_merge([
            'available' => true,
            'activity_by_month' => $activity,
            'activity_by_module_month' => $moduleSeries,
            'top_months' => $topMonths,
            'module_timeline' => $moduleTimeline,
            'total_events' => array_sum($activity),
        ], $this->affiliates(), $this->selfServiceSchedule());
    }

    /**
     * Afiliados únicos que interactuaron con la plataforma, uniendo todos los módulos.
     *
     * @return array<string, mixed>
     */
    private function affiliates(): array
    {
        $documents = [];

        foreach ($this->affiliateSources() as $module => $source) {
            if (! $this->hasTables($source['table'])) {
                continue;
            }

            $rows = $this->inPeriod($source['query'], $source['date'])
                ->whereNotNull($source['document'])
                ->selectRaw("{$source['document']} as document, DATE_FORMAT({$source['date']}, '%Y-%m') as month")
                ->distinct()
                ->toBase()
                ->cursor();

            foreach ($rows as $row) {
                $document = $this->normalizeDocument($row->document);
                if ($document === '') {
                    continue;
                }

                $documents[$document]['modules'][$module] = true;
                $documents[$document]['months'][$row->month] = true;
            }
        }

        $activeByMonth = [];
        $moduleCounts = ['1' => 0, '2' => 0, '3+' => 0];
        $returning = 0;
        foreach ($documents as $document) {
            foreach (array_keys($document['months']) as $month) {
                $activeByMonth[$month] = ($activeByMonth[$month] ?? 0) + 1;
            }

            $modules = count($document['modules']);
            $moduleCounts[$modules >= 3 ? '3+' : (string) $modules]++;
            $returning += count($document['months']) >= 2 ? 1 : 0;
        }

        $unique = count($documents);
        $base = config('annual_impact.affiliate_base');

        return [
            'unique_affiliates' => $unique,
            'affiliate_base' => $base,
            'affiliate_reach_percentage' => $base ? $this->percentage($unique, (int) $base) : null,
            'active_affiliates_by_month' => $this->period->fillMonths($activeByMonth),
            'returning_affiliates' => $returning,
            'returning_share' => $this->percentage($returning, $unique),
            'affiliates_by_modules_used' => $moduleCounts,
            'affiliate_sources' => array_keys($this->affiliateSources()),
        ];
    }

    /**
     * Cuándo hacen sus trámites los afiliados (autoservicio): día, hora y fuera de horario.
     *
     * @return array<string, mixed>
     */
    private function selfServiceSchedule(): array
    {
        $startHour = (int) config('annual_impact.business_hours.start_hour', 8);
        $endHour = (int) config('annual_impact.business_hours.end_hour', 18);
        $heatmap = [];
        $total = 0;
        $outside = 0;

        foreach ($this->selfServiceSources() as $source) {
            if (! $this->hasTables($source['table'])) {
                continue;
            }

            $rows = $this->inPeriod($source['query'], $source['date'])
                ->whereNotNull($source['date'])
                ->selectRaw("DAYOFWEEK({$source['date']}) as weekday, HOUR({$source['date']}) as hour, COUNT(*) as total")
                ->groupBy('weekday', 'hour')
                ->toBase()
                ->get();

            foreach ($rows as $row) {
                $weekday = (int) $row->weekday;
                $hour = (int) $row->hour;
                $count = (int) $row->total;
                $heatmap[self::WEEKDAYS[$weekday]][$hour] = ($heatmap[self::WEEKDAYS[$weekday]][$hour] ?? 0) + $count;
                $total += $count;

                if (in_array($weekday, [1, 7], true) || $hour < $startHour || $hour >= $endHour) {
                    $outside += $count;
                }
            }
        }

        $byWeekday = array_map(fn (array $hours): int => array_sum($hours), $heatmap);
        $byHour = [];
        foreach ($heatmap as $hours) {
            foreach ($hours as $hour => $count) {
                $byHour[$hour] = ($byHour[$hour] ?? 0) + $count;
            }
        }
        ksort($byHour);
        foreach ($heatmap as &$hours) {
            ksort($hours);
        }
        unset($hours);

        return [
            'self_service_transactions' => $total,
            'outside_business_hours' => $outside,
            'outside_business_hours_share' => $this->percentage($outside, $total),
            'business_hours' => "Lunes a viernes de {$startHour}:00 a {$endHour}:00",
            'self_service_by_weekday' => $byWeekday,
            'self_service_by_hour' => $byHour,
            'self_service_heatmap' => $heatmap,
        ];
    }

    /**
     * @return array<string, array{table: string, query: Builder<\Illuminate\Database\Eloquent\Model>, document: string, date: string}>
     */
    private function affiliateSources(): array
    {
        return [
            'requests' => ['table' => 'request_forms', 'query' => RequestForm::query(), 'document' => 'document_number', 'date' => 'created_at'],
            'certificates' => ['table' => 'certificado_convenio_records', 'query' => CertificadoConvenioRecord::query(), 'document' => 'document_number', 'date' => 'generated_at'],
            'convenios' => ['table' => 'convenio_email_tracking', 'query' => ConvenioEmailTracking::query()->real(), 'document' => 'documento', 'date' => 'firmado_afiliado_at'],
            'sst' => ['table' => 'sst_delivery_records', 'query' => SstDeliveryRecord::query(), 'document' => 'affiliate_document_number', 'date' => 'delivered_at'],
            'sst_returns' => ['table' => 'sst_return_records', 'query' => SstReturnRecord::query(), 'document' => 'affiliate_document_number', 'date' => 'returned_at'],
            'wellness_deliveries' => ['table' => 'wellness_delivery_requests', 'query' => WellnessDeliveryRequest::query(), 'document' => 'documento_afiliado', 'date' => 'created_at'],
            'socio_demographic_surveys' => ['table' => 'socio_demographic_surveys', 'query' => SocioDemographicSurvey::query(), 'document' => 'numero_documento', 'date' => 'created_at'],
            'vaccination_surveys' => ['table' => 'vaccination_surveys', 'query' => VaccinationSurvey::query(), 'document' => 'numero_documento', 'date' => 'created_at'],
            'elections' => ['table' => 'votes', 'query' => Vote::query(), 'document' => 'voter_document_number', 'date' => 'vote_timestamp'],
            'assemblies' => ['table' => 'assembly_attendances', 'query' => AssemblyAttendance::query(), 'document' => 'document_number', 'date' => 'authenticated_at'],
        ];
    }

    /**
     * Acciones que el afiliado hace por su cuenta, sin un funcionario.
     *
     * @return list<array{table: string, query: Builder<\Illuminate\Database\Eloquent\Model>, date: string}>
     */
    private function selfServiceSources(): array
    {
        return [
            ['table' => 'request_forms', 'query' => RequestForm::query(), 'date' => 'created_at'],
            ['table' => 'certificado_convenio_records', 'query' => CertificadoConvenioRecord::query(), 'date' => 'generated_at'],
            ['table' => 'convenio_email_tracking', 'query' => ConvenioEmailTracking::query()->real(), 'date' => 'firmado_afiliado_at'],
            ['table' => 'socio_demographic_surveys', 'query' => SocioDemographicSurvey::query(), 'date' => 'created_at'],
            ['table' => 'vaccination_surveys', 'query' => VaccinationSurvey::query(), 'date' => 'created_at'],
            ['table' => 'votes', 'query' => Vote::query(), 'date' => 'vote_timestamp'],
            ['table' => 'chatbot_conversations', 'query' => ChatbotConversation::query(), 'date' => 'created_at'],
        ];
    }
}
