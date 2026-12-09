<?php

namespace App\Services\Metrics\AnnualImpact;

use App\Services\Metrics\AnnualImpact\Sections\OverviewSection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Empaqueta el reporte en un ZIP (JSON + CSV) y lo guarda en un disco.
 */
class AnnualImpactExportWriter
{
    /**
     * @param  array<string, mixed>  $report
     * @return array<string, string> Nombre de archivo => contenido.
     */
    public function files(array $report): array
    {
        $files = [
            'LEEME.txt' => $this->readme($report),
            'metrics.json' => (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'headline_kpis.csv' => $this->csv(['eje', 'kpi', 'valor', 'frase', 'fuente'], array_map(
                fn (array $kpi): array => [$kpi['axis'], $kpi['kpi'], $kpi['value'], $kpi['phrase'], $kpi['source']],
                data_get($report, 'executive_value.headline_kpis', []),
            )),
            'monthly_overview.csv' => $this->monthlyOverview($report),
            'module_timeline.csv' => $this->csv(['modulo', 'nombre', 'primer_mes_con_uso', 'mes_pico', 'total_mes_pico', 'total_eventos'], array_map(
                fn (array $row): array => [$row['module'], $row['label'], $row['first_active_month'], $row['peak_month']['month'] ?? '', $row['peak_month']['total'] ?? '', $row['total_events']],
                data_get($report, 'overview.module_timeline', []),
            )),
            'digital_transactions.csv' => $this->csv(['proceso', 'cantidad', 'metrica'], array_map(
                fn (array $row): array => [$row['label'], $row['count'], $row['metric']],
                data_get($report, 'time_saved.digital_transactions', []),
            )),
            'investment.csv' => $this->csv(['indicador', 'valor'], array_map(
                fn (string $key, mixed $value): array => [$key, $value],
                array_keys(collect(data_get($report, 'time_saved.investment', []))->except('items')->all()),
                array_values(collect(data_get($report, 'time_saved.investment', []))->except('items')->all()),
            )),
            'time_saved_estimate.csv' => $this->csv(['proceso', 'cantidad', 'minutos_manual', 'minutos_digital', 'minutos_ahorrados_por_unidad', 'horas_ahorradas', 'metrica', 'supuesto'], array_map(
                fn (array $row): array => [$row['label'], $row['count'], $row['manual_minutes'], $row['digital_minutes'], $row['minutes_saved_per_unit'], $row['hours_saved'], $row['metric'], $row['assumption']],
                data_get($report, 'time_saved.processes', []),
            )),
            'requests_by_type_month.csv' => $this->matrix(data_get($report, 'requests.by_type_month', []), 'tipo'),
            'requests_processing_by_type.csv' => $this->csv(['tipo', 'nombre', 'gestionadas', 'promedio_horas', 'mediana_horas', 'p90_horas'], array_map(
                fn (string $type, array $row): array => [$type, $row['label'], $row['count'], $row['average_hours'], $row['median_hours'], $row['p90_hours']],
                array_keys(data_get($report, 'requests.processing_time_by_type', [])),
                array_values(data_get($report, 'requests.processing_time_by_type', [])),
            )),
            'convenios_funnel_month.csv' => $this->matrix(data_get($report, 'convenios.funnel_by_month', []), 'etapa'),
            'staff_ranking.csv' => $this->csv(['funcionario', 'roles', 'acciones_totales', 'modulos', 'detalle'], array_map(
                fn (array $row): array => [$row['name'], $row['roles'], $row['total_actions'], implode(' | ', $row['modules']), json_encode($row['actions'], JSON_UNESCAPED_UNICODE)],
                data_get($report, 'staff.ranking', []),
            )),
            'improvement_signals.csv' => $this->csv(['modulo', 'indicador', 'valor', 'sugerencia'], array_map(
                fn (array $row): array => [$row['module'], $row['indicator'], $row['value'], $row['suggestion']],
                data_get($report, 'improvement_areas.signals', []),
            )),
            'chatbot_disliked_samples.csv' => $this->csv(['fecha', 'pregunta', 'respuesta'], array_map(
                fn (array $row): array => [$row['date'], $row['question'], $row['answer']],
                data_get($report, 'chatbot.disliked_samples', []),
            )),
            'self_service_heatmap.csv' => $this->heatmap(data_get($report, 'overview.self_service_heatmap', [])),
            'elections.csv' => $this->csv(['eleccion', 'nombre', 'votos', 'votantes_unicos', 'primer_voto', 'ultimo_voto'], array_map(
                fn (array $row): array => [$row['election_key'], $row['name'], $row['votes'], $row['unique_voters'], $row['first_vote_at'], $row['last_vote_at']],
                data_get($report, 'elections.elections', []),
            )),
            'assemblies.csv' => $this->csv(['asamblea', 'fecha', 'asistentes', 'delegados', 'preguntas', 'votos', 'votos_por_pregunta', 'poderes', 'firmas_digitales', 'horas_de_sesion'], array_map(
                fn (array $row): array => [$row['name'], $row['start_date'], $row['attendances'], $row['delegates'], $row['questions'], $row['votes'], $row['average_votes_per_question'], $row['proxies'], $row['digital_signatures'], $row['session_hours']],
                data_get($report, 'assemblies.assemblies', []),
            )),
            'top_affiliates_requests.csv' => $this->csv(['documento', 'nombre', 'solicitudes', 'porcentaje'], array_map(
                fn (array $row): array => [$row['document_number'], $row['name'], $row['count'], $row['percentage']],
                data_get($report, 'requests.top_affiliates', []),
            )),
        ];

        if (! data_get($report, 'time_saved.estimated')) {
            unset($files['time_saved_estimate.csv']);
        }

        return $files;
    }

    /**
     * Crea el ZIP, lo sube al disco y devuelve la ruta.
     *
     * @param  array<string, mixed>  $report
     */
    public function store(array $report, string $disk, string $directory): string
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'annual-impact-');
        $zip = new ZipArchive;

        if ($temporaryPath === false || $zip->open($temporaryPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el archivo ZIP temporal.');
        }

        foreach ($this->files($report) as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        $path = trim($directory, '/').'/prosalud-impacto-anual.zip';
        $stream = fopen($temporaryPath, 'rb');

        try {
            Storage::disk($disk)->writeStream($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            @unlink($temporaryPath);
        }

        return $path;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function monthlyOverview(array $report): string
    {
        $activity = data_get($report, 'overview.activity_by_month', []);
        $modules = data_get($report, 'overview.activity_by_module_month', []);
        $activeAffiliates = data_get($report, 'overview.active_affiliates_by_month', []);
        $hoursSaved = data_get($report, 'time_saved.by_month', []);
        $cumulativeValue = data_get($report, 'time_saved.return_on_investment.cumulative_value_by_month', []);

        $headers = ['mes', 'actividad_total', 'afiliados_activos'];
        foreach (array_keys($modules) as $module) {
            $headers[] = $module;
        }
        $estimated = (bool) data_get($report, 'time_saved.estimated');
        if ($estimated) {
            $headers[] = 'horas_ahorradas_estimadas';
            $headers[] = 'valor_acumulado_estimado_cop';
        }

        $rows = [];
        foreach (array_keys($activity) as $month) {
            $row = [$month, $activity[$month] ?? 0, $activeAffiliates[$month] ?? 0];
            foreach ($modules as $series) {
                $row[] = $series[$month] ?? 0;
            }
            if ($estimated) {
                $row[] = $hoursSaved[$month] ?? 0;
                $row[] = $cumulativeValue[$month] ?? '';
            }
            $rows[] = $row;
        }

        return $this->csv($headers, $rows);
    }

    /**
     * Convierte {fila => {mes => valor}} en una tabla con un mes por columna.
     *
     * @param  array<string, array<string, int|float>>  $matrix
     */
    private function matrix(array $matrix, string $rowLabel): string
    {
        $months = collect($matrix)->flatMap(fn (array $series): array => array_keys($series))->unique()->sort()->values()->all();

        $rows = [];
        foreach ($matrix as $label => $series) {
            $rows[] = [$label, ...array_map(fn (string $month): int|float => $series[$month] ?? 0, $months), array_sum($series)];
        }

        return $this->csv([$rowLabel, ...$months, 'total'], $rows);
    }

    /**
     * @param  array<string, array<int, int>>  $heatmap
     */
    private function heatmap(array $heatmap): string
    {
        $rows = [];
        foreach ($heatmap as $weekday => $hours) {
            $rows[] = [$weekday, ...array_map(fn (int $hour): int => $hours[$hour] ?? 0, range(0, 23))];
        }

        return $this->csv(['dia', ...array_map(fn (int $hour): string => sprintf('%02d:00', $hour), range(0, 23))], $rows);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<mixed>>  $rows
     */
    private function csv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $headers, ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn (mixed $value): string => is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE), $row), ',', '"', '');
        }

        rewind($handle);
        $contents = (string) stream_get_contents($handle);
        fclose($handle);

        return $contents;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function readme(array $report): string
    {
        $period = data_get($report, 'metadata.period.description', '');
        $modules = implode("\n", array_map(fn (string $label): string => "  - {$label}", OverviewSection::MODULES));

        return <<<TXT
        Impacto del ecosistema digital ProSalud
        Período: {$period}
        Generado: {$report['metadata']['generated_at']}

        Archivos:
          headline_kpis.csv            Cifras para gerencia, con frase lista para citar y su fuente.
          monthly_overview.csv         Una fila por mes: actividad total, afiliados activos y cada módulo.
          module_timeline.csv          Primer mes de uso y mes pico de cada módulo (evolución de la plataforma).
          digital_transactions.csv     Trámites y registros digitales medidos, por proceso.
          investment.csv               Inversión, costo por trámite, por afiliado y por mes (sin supuestos).
          time_saved_estimate.csv      Solo con --estimate-savings: escenario de tiempo ahorrado con supuestos.
          requests_*.csv               Solicitudes por tipo y mes, y tiempos de gestión.
          convenios_funnel_month.csv   Generados, enviados, firmados y completados por mes.
          staff_ranking.csv            Acciones registradas por funcionario y módulos que usa.
          improvement_signals.csv      Indicadores que señalan oportunidades de mejora.
          chatbot_disliked_samples.csv Preguntas con respuesta marcada como no útil.
          self_service_heatmap.csv     Trámites de autoservicio por día de la semana y hora.
          elections.csv, assemblies.csv Votaciones y asambleas realizadas.
          top_affiliates_requests.csv  Afiliados con más solicitudes.
          metrics.json                 Todo el detalle, incluidos supuestos y limitaciones de los datos.

        Módulos medidos:
        {$modules}

        Todo el reporte se basa en datos medidos en la base de datos. El escenario de tiempo ahorrado
        solo aparece si se corrió con --estimate-savings. Las limitaciones de los datos están en
        improvement_areas.data_limitations.
        TXT;
    }
}
