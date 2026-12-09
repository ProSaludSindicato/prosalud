<?php

namespace App\Services\Metrics\AnnualImpact;

use Illuminate\Support\Arr;

/**
 * Convierte los conteos del reporte en tiempo ahorrado, valor en pesos y retorno de la inversión.
 */
class ImpactValueCalculator
{
    /**
     * @param  array<string, mixed>  $results
     * @param  list<array{key: string, label: string, metric: string, monthly_metric?: string|null, manual_minutes: int|float, digital_minutes: int|float, assumption: string}>  $processes
     * @return array{
     *     processes: list<array<string, mixed>>,
     *     by_month: array<string, float>,
     *     totals: array{transactions: int, hours_saved: float, workdays_saved: float, fte_months_saved: float}
     * }
     */
    public function timeSaved(array $results, array $processes, int|float $hoursPerWorkday, int|float $hoursPerFteMonth): array
    {
        $rows = [];
        $byMonth = [];

        foreach ($processes as $process) {
            $count = (int) Arr::get($results, $process['metric'], 0);
            $minutesPerUnit = max(0, (float) $process['manual_minutes'] - (float) $process['digital_minutes']);
            $hours = round($count * $minutesPerUnit / 60, 1);

            $monthly = isset($process['monthly_metric']) ? Arr::get($results, $process['monthly_metric'], []) : [];
            foreach (is_array($monthly) ? $monthly : [] as $month => $monthCount) {
                $byMonth[$month] = ($byMonth[$month] ?? 0) + ((int) $monthCount * $minutesPerUnit / 60);
            }

            $rows[] = [
                'key' => $process['key'],
                'label' => $process['label'],
                'count' => $count,
                'manual_minutes' => $process['manual_minutes'],
                'digital_minutes' => $process['digital_minutes'],
                'minutes_saved_per_unit' => $minutesPerUnit,
                'hours_saved' => $hours,
                'metric' => $process['metric'],
                'assumption' => $process['assumption'],
            ];
        }

        ksort($byMonth);
        $totalHours = round(array_sum(array_column($rows, 'hours_saved')), 1);

        return [
            'processes' => $rows,
            'by_month' => array_map(fn (float|int $hours): float => round($hours, 1), $byMonth),
            'totals' => [
                'transactions' => array_sum(array_column($rows, 'count')),
                'hours_saved' => $totalHours,
                'workdays_saved' => $hoursPerWorkday > 0 ? round($totalHours / $hoursPerWorkday, 1) : 0.0,
                'fte_months_saved' => $hoursPerFteMonth > 0 ? round($totalHours / $hoursPerFteMonth, 1) : 0.0,
            ],
        ];
    }

    /**
     * Indicadores de la inversión que solo usan datos medidos (sin supuestos de tiempo).
     *
     * @param  list<array{label: string, amount_cop: int|float}>  $investment
     * @return array<string, mixed>
     */
    public function investmentEfficiency(array $investment, int $transactions, int $uniqueAffiliates, int|float|null $affiliateBase, int $monthsInOperation): array
    {
        $total = (int) round(array_sum(array_column($investment, 'amount_cop')));
        $divide = fn (int|float|null $divisor): ?int => $divisor !== null && $divisor > 0 ? (int) round($total / $divisor) : null;

        return [
            'items' => $investment,
            'total_cop' => $total,
            'months_in_operation' => $monthsInOperation,
            'cost_per_month_cop' => $divide($monthsInOperation),
            'cost_per_transaction_cop' => $divide($transactions),
            'cost_per_affiliate_served_cop' => $divide($uniqueAffiliates),
            'cost_per_affiliate_in_base_cop' => $divide($affiliateBase),
            'cost_per_affiliate_in_base_per_month_cop' => $affiliateBase && $monthsInOperation > 0
                ? (int) round($total / $affiliateBase / $monthsInOperation)
                : null,
        ];
    }

    /**
     * @param  array{by_month: array<string, float>, totals: array{transactions: int, hours_saved: float}}  $timeSaved
     * @param  list<array{label: string, amount_cop: int|float}>  $investment
     * @return array<string, mixed>
     */
    public function returnOnInvestment(array $timeSaved, int|float|null $hourlyCost, array $investment): array
    {
        $totalInvestment = (int) round(array_sum(array_column($investment, 'amount_cop')));
        $hours = (float) $timeSaved['totals']['hours_saved'];
        $transactions = (int) $timeSaved['totals']['transactions'];

        if ($hourlyCost === null || $hourlyCost <= 0) {
            return [
                'available' => false,
                'investment' => $investment,
                'investment_total_cop' => $totalInvestment,
                'cost_per_transaction_cop' => $transactions > 0 ? (int) round($totalInvestment / $transactions) : null,
                'note' => 'Sin costo por hora configurado: no se calcula el valor en pesos.',
            ];
        }

        $value = (int) round($hours * $hourlyCost);
        $cumulative = 0.0;
        $cumulativeByMonth = [];
        $paybackMonth = null;
        foreach ($timeSaved['by_month'] as $month => $monthHours) {
            $cumulative += $monthHours * $hourlyCost;
            $cumulativeByMonth[$month] = (int) round($cumulative);
            if ($paybackMonth === null && $totalInvestment > 0 && $cumulative >= $totalInvestment) {
                $paybackMonth = $month;
            }
        }

        $monthsWithData = count(array_filter($timeSaved['by_month'], fn ($monthHours): bool => $monthHours > 0));
        $averageMonthlyValue = $monthsWithData > 0 ? $value / $monthsWithData : 0.0;

        return [
            'available' => true,
            'hourly_cost_cop' => $hourlyCost,
            'investment' => $investment,
            'investment_total_cop' => $totalInvestment,
            'value_generated_cop' => $value,
            'net_value_cop' => (int) round($value - $totalInvestment),
            'roi_percentage' => $totalInvestment > 0 ? round((($value - $totalInvestment) / $totalInvestment) * 100, 1) : null,
            'value_multiple' => $totalInvestment > 0 ? round($value / $totalInvestment, 2) : null,
            'cost_per_transaction_cop' => $transactions > 0 ? (int) round($totalInvestment / $transactions) : null,
            'average_monthly_value_cop' => (int) round($averageMonthlyValue),
            'payback_month' => $paybackMonth,
            'estimated_payback_months' => $averageMonthlyValue > 0 ? round($totalInvestment / $averageMonthlyValue, 1) : null,
            'cumulative_value_by_month' => $cumulativeByMonth,
        ];
    }
}
