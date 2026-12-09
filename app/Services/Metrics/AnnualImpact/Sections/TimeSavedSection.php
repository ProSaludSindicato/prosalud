<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Services\Metrics\AnnualImpact\ImpactValueCalculator;

class TimeSavedSection extends AbstractSection
{
    public function __construct(private readonly ImpactValueCalculator $calculator) {}

    public function key(): string
    {
        return 'time_saved';
    }

    protected function build(array $results): array
    {
        $timeSaved = $this->calculator->timeSaved(
            $results,
            config('annual_impact.time_savings', []),
            config('annual_impact.hours_per_workday', 8),
            config('annual_impact.hours_per_fte_month', 160),
        );

        $timeSaved['by_month'] = $this->period->fillMonths($timeSaved['by_month']);

        return array_merge($timeSaved, [
            'paper' => $this->paper($results),
            'return_on_investment' => $this->calculator->returnOnInvestment(
                $timeSaved,
                config('annual_impact.hourly_cost_cop'),
                config('annual_impact.investment', []),
            ),
            'note' => 'Los minutos por proceso son estimaciones a validar con ProSalud. '
                .'Los conteos crudos permiten recalcular con otros supuestos.',
        ]);
    }

    /**
     * Hojas de papel que se dejaron de imprimir (estimación).
     *
     * @param  array<string, mixed>  $results
     * @return array<string, int>
     */
    private function paper(array $results): array
    {
        $signatures = [
            'convenios_paginas_firmadas' => (int) data_get($results, 'convenios.pages_signed_digitally', 0),
            'actas_entrega_sst' => (int) data_get($results, 'sst.digital_signatures', 0),
            'actas_entrega_bienestar' => (int) data_get($results, 'wellness_deliveries.digital_signatures', 0),
            'encuestas' => (int) data_get($results, 'surveys.total', 0),
            'planillas_asistencia_asamblea' => (int) data_get($results, 'assemblies.totals.digital_signatures', 0),
            'tarjetones_votacion' => (int) data_get($results, 'elections.total_votes', 0),
            'certificados' => (int) data_get($results, 'certificates.total', 0),
        ];

        return array_merge($signatures, ['total_sheets' => array_sum($signatures)]);
    }
}
