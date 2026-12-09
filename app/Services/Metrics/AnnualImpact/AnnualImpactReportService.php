<?php

namespace App\Services\Metrics\AnnualImpact;

use App\Services\Metrics\AnnualImpact\Sections\AssembliesSection;
use App\Services\Metrics\AnnualImpact\Sections\CertificatesSection;
use App\Services\Metrics\AnnualImpact\Sections\ChatbotSection;
use App\Services\Metrics\AnnualImpact\Sections\ContentSection;
use App\Services\Metrics\AnnualImpact\Sections\ConveniosSection;
use App\Services\Metrics\AnnualImpact\Sections\ElectionsSection;
use App\Services\Metrics\AnnualImpact\Sections\ExecutiveValueSection;
use App\Services\Metrics\AnnualImpact\Sections\ImprovementAreasSection;
use App\Services\Metrics\AnnualImpact\Sections\InventorySection;
use App\Services\Metrics\AnnualImpact\Sections\OverviewSection;
use App\Services\Metrics\AnnualImpact\Sections\RequestsSection;
use App\Services\Metrics\AnnualImpact\Sections\SstSection;
use App\Services\Metrics\AnnualImpact\Sections\StaffSection;
use App\Services\Metrics\AnnualImpact\Sections\SurveysSection;
use App\Services\Metrics\AnnualImpact\Sections\TimeSavedSection;
use App\Services\Metrics\AnnualImpact\Sections\WellnessDeliveriesSection;
use App\Services\Metrics\AnnualImpact\Sections\WellnessSection;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reúne las métricas de uso e impacto de la plataforma. Solo lee datos.
 */
class AnnualImpactReportService
{
    /**
     * Secciones por módulo, que se pueden filtrar con --sections.
     *
     * @var list<class-string<MetricsSection>>
     */
    public const MODULE_SECTIONS = [
        RequestsSection::class,
        CertificatesSection::class,
        ConveniosSection::class,
        SstSection::class,
        InventorySection::class,
        WellnessSection::class,
        WellnessDeliveriesSection::class,
        SurveysSection::class,
        ElectionsSection::class,
        AssembliesSection::class,
        ChatbotSection::class,
        ContentSection::class,
        StaffSection::class,
    ];

    /**
     * Secciones que resumen a las anteriores; siempre se calculan, en este orden.
     *
     * @var list<class-string<MetricsSection>>
     */
    public const SUMMARY_SECTIONS = [
        OverviewSection::class,
        TimeSavedSection::class,
        ImprovementAreasSection::class,
        ExecutiveValueSection::class,
    ];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  list<string>|null  $only  Claves de las secciones por módulo a calcular (null = todas).
     * @return array<string, mixed>
     */
    public function generate(MetricsPeriod $period, ?array $only = null): array
    {
        $results = [];
        $errors = [];

        foreach ([...self::MODULE_SECTIONS, ...self::SUMMARY_SECTIONS] as $sectionClass) {
            /** @var MetricsSection $section */
            $section = $this->container->make($sectionClass);
            $isModule = in_array($sectionClass, self::MODULE_SECTIONS, true);

            if ($isModule && $only !== null && ! in_array($section->key(), $only, true)) {
                continue;
            }

            try {
                $results[$section->key()] = $section->collect($period, $results);
            } catch (Throwable $exception) {
                Log::warning('annual_impact.section_failed', ['section' => $section->key(), 'error' => $exception->getMessage()]);
                $errors[] = ['section' => $section->key(), 'error' => $exception->getMessage()];
                $results[$section->key()] = ['available' => false, 'error' => $exception->getMessage()];
            }
        }

        return [
            'metadata' => $this->metadata($period),
            ...$results,
            'errors' => $errors,
        ];
    }

    /**
     * @return list<string>
     */
    public static function moduleSectionKeys(): array
    {
        return array_map(
            fn (string $sectionClass): string => app($sectionClass)->key(),
            self::MODULE_SECTIONS,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function metadata(MetricsPeriod $period): array
    {
        return [
            'title' => 'Impacto del ecosistema digital ProSalud',
            'generated_at' => now()->toIso8601String(),
            'environment' => config('app.env'),
            'timezone' => config('app.timezone'),
            'period' => $period->toArray(),
            'modules' => OverviewSection::MODULES,
            'assumptions' => [
                'estimate_time_savings' => config('annual_impact.estimate_time_savings'),
                'hourly_cost_cop' => config('annual_impact.hourly_cost_cop'),
                'investment' => config('annual_impact.investment'),
                'affiliate_base' => config('annual_impact.affiliate_base'),
                'business_hours' => config('annual_impact.business_hours'),
                'hours_per_workday' => config('annual_impact.hours_per_workday'),
                'hours_per_fte_month' => config('annual_impact.hours_per_fte_month'),
                'time_savings' => config('annual_impact.time_savings'),
            ],
            'notes' => [
                'Los convenios marcados como prueba (is_test) se excluyen.',
                'Las cifras son datos medidos. time_savings y hourly_cost_cop solo se usan si estimate_time_savings es true.',
                'Las series mensuales usan la fecha propia de cada evento (creación, envío, firma, entrega, voto).',
            ],
        ];
    }
}
