<?php

namespace App\Services\Metrics\AnnualImpact;

interface MetricsSection
{
    /**
     * Clave de la sección dentro del reporte (por ejemplo "requests").
     */
    public function key(): string;

    /**
     * Calcula las métricas de la sección.
     *
     * @param  array<string, mixed>  $results  Resultados de las secciones ya calculadas.
     * @return array<string, mixed>
     */
    public function collect(MetricsPeriod $period, array $results): array;
}
