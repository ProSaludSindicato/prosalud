<?php

namespace App\Console\Commands;

use App\Services\Metrics\AnnualImpact\AnnualImpactExportWriter;
use App\Services\Metrics\AnnualImpact\AnnualImpactReportService;
use App\Services\Metrics\AnnualImpact\MetricsPeriod;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

class GenerateAnnualImpactReportCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'metrics:annual-impact
                            {--from= : Fecha inicial (Y-m-d). Por defecto, la salida a producción (launch_date)}
                            {--to= : Fecha final (Y-m-d). Por defecto, hoy}
                            {--disk=prosalud-private : Disco donde se guarda el ZIP}
                            {--sections= : Secciones por módulo separadas por coma (por defecto, todas)}
                            {--affiliate-base= : Total de afiliados, para calcular la cobertura}
                            {--investment= : Inversión total en COP (reemplaza la del config)}
                            {--estimate-savings : Agrega el escenario estimado de tiempo ahorrado (usa supuestos, no datos medidos)}
                            {--hourly-cost= : Costo de una hora de trabajo en COP, para el escenario estimado}
                            {--print-json : Imprime además el JSON completo en la consola}';

    /**
     * @var string
     */
    protected $description = 'Exporta (solo lectura) las métricas de uso, ahorro y retorno de la plataforma en un ZIP';

    public function handle(AnnualImpactReportService $service, AnnualImpactExportWriter $writer): int
    {
        try {
            $period = MetricsPeriod::make($this->option('from') ?: config('annual_impact.launch_date'), $this->option('to'));
        } catch (InvalidFormatException) {
            $this->error('Fecha inválida. Usa el formato Y-m-d, por ejemplo --from=2025-12-01.');

            return self::FAILURE;
        }

        if ($period->from !== null && $period->from->greaterThan($period->to)) {
            $this->error('La fecha inicial no puede ser posterior a la final.');

            return self::FAILURE;
        }

        if (! $this->applyOverrides()) {
            return self::FAILURE;
        }

        $sections = $this->sections();
        if ($sections === false) {
            return self::FAILURE;
        }

        $this->info('Calculando métricas: '.$period->toArray()['description']);
        $report = $service->generate($period, $sections);

        $disk = (string) $this->option('disk');
        try {
            $path = $writer->store($report, $disk, 'reports/annual-impact/'.now()->format('Ymd-His'));
        } catch (Throwable $exception) {
            $this->error("No se pudo guardar el ZIP en el disco {$disk}: {$exception->getMessage()}");
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE));

            return self::FAILURE;
        }

        $this->printSummary($report);
        $this->newLine();
        $this->info("ZIP guardado en el disco {$disk}: {$path}");
        $this->printDownloadLink($disk, $path);

        if ($report['errors'] !== []) {
            $this->warn('Secciones con error (el resto se generó):');
            foreach ($report['errors'] as $error) {
                $this->warn("  - {$error['section']}: {$error['error']}");
            }
        }

        if ($this->option('print-json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE));
        }

        return self::SUCCESS;
    }

    private function applyOverrides(): bool
    {
        if ($this->option('estimate-savings')) {
            config(['annual_impact.estimate_time_savings' => true]);
        }

        foreach (['affiliate-base' => 'affiliate_base', 'investment' => 'investment', 'hourly-cost' => 'hourly_cost_cop'] as $option => $key) {
            $value = $this->option($option);
            if ($value === null || $value === '') {
                continue;
            }

            if (! is_numeric($value) || (float) $value <= 0) {
                $this->error("--{$option} debe ser un número mayor que cero.");

                return false;
            }

            config(["annual_impact.{$key}" => $key === 'investment'
                ? [['label' => 'Inversión total (indicada al ejecutar el comando)', 'amount_cop' => (float) $value]]
                : (float) $value]);
        }

        return true;
    }

    /**
     * @return list<string>|false|null
     */
    private function sections(): array|false|null
    {
        $option = $this->option('sections');
        if ($option === null || $option === '') {
            return null;
        }

        $available = AnnualImpactReportService::moduleSectionKeys();
        $sections = array_values(array_filter(array_map('trim', explode(',', (string) $option))));
        $unknown = array_diff($sections, $available);

        if ($unknown !== []) {
            $this->error('Secciones desconocidas: '.implode(', ', $unknown).'. Disponibles: '.implode(', ', $available));

            return false;
        }

        return $sections;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function printSummary(array $report): void
    {
        $kpis = data_get($report, 'executive_value.headline_kpis', []);

        if ($kpis !== []) {
            $this->newLine();
            $this->table(['Eje', 'Indicador', 'Valor'], array_map(
                fn (array $kpi): array => [
                    $kpi['axis'],
                    $kpi['kpi'],
                    is_numeric($kpi['value']) ? number_format((float) $kpi['value'], is_float($kpi['value']) ? 1 : 0, ',', '.') : $kpi['value'],
                ],
                $kpis,
            ));
        }

        $topMonths = data_get($report, 'overview.top_months', []);
        if ($topMonths !== []) {
            $this->line('Meses de mayor uso: '.collect($topMonths)->take(3)->map(fn ($total, $month): string => "{$month} ({$total})")->implode(', '));
        }
    }

    private function printDownloadLink(string $disk, string $path): void
    {
        try {
            $url = Storage::disk($disk)->temporaryUrl($path, now()->addHour());
            $this->info('Enlace de descarga (válido 1 hora):');
            $this->line($url);
        } catch (Throwable) {
            $this->line('El disco no genera enlaces temporales: descarga el archivo desde el bucket o usa --print-json.');
        }
    }
}
