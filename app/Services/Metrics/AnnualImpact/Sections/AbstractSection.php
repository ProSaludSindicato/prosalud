<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Services\Metrics\AnnualImpact\MetricsPeriod;
use App\Services\Metrics\AnnualImpact\MetricsSection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

abstract class AbstractSection implements MetricsSection
{
    protected MetricsPeriod $period;

    /**
     * @param  array<string, mixed>  $results
     * @return array<string, mixed>
     */
    public function collect(MetricsPeriod $period, array $results): array
    {
        $this->period = $period;

        return $this->build($results);
    }

    /**
     * @param  array<string, mixed>  $results
     * @return array<string, mixed>
     */
    abstract protected function build(array $results): array;

    protected function hasTables(string ...$tables): bool
    {
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected function inPeriod(Builder $query, string $column): Builder
    {
        $query = clone $query;

        if ($this->period->from !== null) {
            $query->where($column, '>=', $this->period->from);
        }

        return $query->where($column, '<=', $this->period->to);
    }

    /**
     * Conteo mensual de registros según una columna de fecha, con meses vacíos en cero.
     *
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @return array<string, int>
     */
    protected function monthly(Builder $query, string $column, string $aggregate = 'COUNT(*)'): array
    {
        $rows = $this->inPeriod($query, $column)
            ->whereNotNull($column)
            ->selectRaw("DATE_FORMAT({$column}, '%Y-%m') as month, {$aggregate} as total")
            ->groupBy('month')
            ->orderBy('month')
            ->toBase()
            ->pluck('total', 'month')
            ->map(fn ($value): int => (int) $value)
            ->all();

        return $this->period->fillMonths($rows);
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @return array<string, int>
     */
    protected function countBy(Builder $query, string $column, ?int $limit = null, string $emptyLabel = '(sin dato)'): array
    {
        $rows = (clone $query)
            ->selectRaw("{$column} as label, COUNT(*) as total")
            ->groupBy($column)
            ->orderByDesc('total')
            ->toBase()
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $label = trim((string) ($row->label ?? ''));
            $label = $label === '' ? $emptyLabel : $label;
            $counts[$label] = ($counts[$label] ?? 0) + (int) $row->total;
        }

        arsort($counts);

        return $limit !== null ? array_slice($counts, 0, $limit, true) : $counts;
    }

    /**
     * Estadísticas de duración (en horas) entre dos columnas de fecha.
     *
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @return array{count: int, average_hours: float|null, median_hours: float|null, p90_hours: float|null, by_quarter: array<string, array{count: int, median_hours: float|null}>}
     */
    protected function durationBetween(Builder $query, string $fromColumn, string $toColumn): array
    {
        $rows = (clone $query)
            ->whereNotNull($fromColumn)
            ->whereNotNull($toColumn)
            ->whereColumn($toColumn, '>=', $fromColumn)
            ->selectRaw("TIMESTAMPDIFF(MINUTE, {$fromColumn}, {$toColumn}) as minutes, {$fromColumn} as started_at")
            ->toBase()
            ->cursor();

        $all = [];
        $byQuarter = [];
        foreach ($rows as $row) {
            $hours = ((int) $row->minutes) / 60;
            $all[] = $hours;
            $byQuarter[$this->quarterOf((string) $row->started_at)][] = $hours;
        }

        ksort($byQuarter);

        return array_merge($this->stats($all), [
            'by_quarter' => array_map(
                fn (array $values): array => ['count' => count($values), 'median_hours' => $this->percentile($values, 50)],
                $byQuarter,
            ),
        ]);
    }

    /**
     * @param  list<float>  $values
     * @return array{count: int, average_hours: float|null, median_hours: float|null, p90_hours: float|null}
     */
    protected function stats(array $values): array
    {
        $count = count($values);

        return [
            'count' => $count,
            'average_hours' => $count > 0 ? round(array_sum($values) / $count, 1) : null,
            'median_hours' => $this->percentile($values, 50),
            'p90_hours' => $this->percentile($values, 90),
        ];
    }

    /**
     * @param  list<float>  $values
     */
    protected function percentile(array $values, int $percentile): ?float
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $index = ($percentile / 100) * (count($values) - 1);
        $lower = (int) floor($index);
        $upper = (int) ceil($index);
        $value = $values[$lower] + ($values[$upper] - $values[$lower]) * ($index - $lower);

        return round($value, 1);
    }

    protected function quarterOf(string $date): string
    {
        $timestamp = strtotime($date);

        return date('Y', $timestamp).'-T'.(int) ceil(((int) date('n', $timestamp)) / 3);
    }

    protected function percentage(int|float $part, int|float $total): float
    {
        return $total > 0 ? round(($part / $total) * 100, 1) : 0.0;
    }

    /**
     * Suma varias series mensuales.
     *
     * @param  array<string, int|float>  ...$series
     * @return array<string, int|float>
     */
    protected function sumSeries(array ...$series): array
    {
        $total = [];
        foreach ($series as $serie) {
            foreach ($serie as $month => $value) {
                $total[$month] = ($total[$month] ?? 0) + $value;
            }
        }

        ksort($total);

        return $total;
    }

    /**
     * Mes con más actividad de una serie mensual.
     *
     * @param  array<string, int|float>  $series
     * @return array{month: string, total: int|float}|null
     */
    protected function peakMonth(array $series): ?array
    {
        if ($series === [] || max($series) <= 0) {
            return null;
        }

        $month = array_search(max($series), $series, true);

        return ['month' => (string) $month, 'total' => $series[$month]];
    }

    protected function normalizeDocument(?string $document): string
    {
        return strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', (string) $document));
    }
}
