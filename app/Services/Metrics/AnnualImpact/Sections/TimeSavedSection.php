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

        $estimate = (bool) config('annual_impact.estimate_time_savings', false);
        $investment = config('annual_impact.investment', []);

        $measured = [
            'estimated' => $estimate,
            'digital_transactions' => array_map(
                fn (array $process): array => ['key' => $process['key'], 'label' => $process['label'], 'count' => $process['count'], 'metric' => $process['metric']],
                $timeSaved['processes'],
            ),
            'paper' => $this->paper($results),
            'investment' => $this->calculator->investmentEfficiency(
                $investment,
                (int) data_get($results, 'overview.total_events', 0),
                (int) data_get($results, 'overview.unique_affiliates', 0),
                config('annual_impact.affiliate_base'),
                $this->monthsInOperation($results),
            ),
        ];

        if (! $estimate) {
            return array_merge($measured, [
                'totals' => ['transactions' => $timeSaved['totals']['transactions']],
                'return_on_investment' => ['available' => false],
                'note' => 'Solo datos medidos. El escenario de tiempo ahorrado está apagado porque no hay tiempos reales '
                    .'del proceso manual; se enciende con --estimate-savings cuando ProSalud los tenga.',
            ]);
        }

        $timeSaved['by_month'] = $this->period->fillMonths($timeSaved['by_month']);

        return array_merge($measured, $timeSaved, [
            'return_on_investment' => $this->calculator->returnOnInvestment(
                $timeSaved,
                config('annual_impact.hourly_cost_cop'),
                $investment,
            ),
            'note' => 'ESCENARIO ESTIMADO: los minutos por proceso y el costo por hora son supuestos, no datos medidos.',
        ]);
    }

    /**
     * Meses desde el primer mes con actividad hasta el final del período.
     *
     * @param  array<string, mixed>  $results
     */
    private function monthsInOperation(array $results): int
    {
        $activity = data_get($results, 'overview.activity_by_month', []);
        $activeMonths = array_keys(array_filter(is_array($activity) ? $activity : [], fn ($total): bool => $total > 0));

        if ($activeMonths === []) {
            return 0;
        }

        return count(array_slice(array_keys($activity), (int) array_search($activeMonths[0], array_keys($activity), true)));
    }

    /**
     * Documentos firmados o generados sin imprimir (conteos medidos).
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
