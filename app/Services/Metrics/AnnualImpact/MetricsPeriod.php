<?php

namespace App\Services\Metrics\AnnualImpact;

use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;

/**
 * Rango de fechas del reporte. Si no hay fecha inicial se toma todo el histórico.
 */
final class MetricsPeriod
{
    public function __construct(
        public readonly ?CarbonImmutable $from,
        public readonly CarbonImmutable $to,
    ) {}

    public static function make(?string $from, ?string $to): self
    {
        return new self(
            $from !== null && $from !== '' ? CarbonImmutable::parse($from)->startOfDay() : null,
            $to !== null && $to !== '' ? CarbonImmutable::parse($to)->endOfDay() : CarbonImmutable::now()->endOfDay(),
        );
    }

    /**
     * Rellena con ceros los meses sin datos, desde el inicio del período (o el primer
     * mes con datos) hasta el mes final.
     *
     * @param  array<string, int|float>  $counts
     * @return array<string, int|float>
     */
    public function fillMonths(array $counts, ?string $firstMonth = null): array
    {
        $start = $this->from?->format('Y-m') ?? $firstMonth ?? (array_key_first($this->sortedKeys($counts)) ?: null);

        if ($start === null) {
            return [];
        }

        $filled = [];
        foreach (CarbonPeriod::create($start.'-01', '1 month', $this->to->startOfMonth()) as $month) {
            $key = $month->format('Y-m');
            $filled[$key] = $counts[$key] ?? 0;
        }

        return $filled;
    }

    /**
     * Indica si el mes final del período está completo (no es el mes en curso).
     */
    public function lastMonthIsComplete(): bool
    {
        return $this->to->greaterThanOrEqualTo($this->to->endOfMonth()->startOfDay());
    }

    /**
     * @return array{from: string|null, to: string, days: int|null, description: string}
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from?->toDateString(),
            'to' => $this->to->toDateString(),
            'days' => $this->from ? (int) $this->from->diffInDays($this->to) + 1 : null,
            'description' => $this->from
                ? "Del {$this->from->format('d/m/Y')} al {$this->to->format('d/m/Y')}"
                : "Desde el inicio de los registros hasta el {$this->to->format('d/m/Y')}",
        ];
    }

    /**
     * @param  array<string, int|float>  $counts
     * @return array<string, int|float>
     */
    private function sortedKeys(array $counts): array
    {
        ksort($counts);

        return $counts;
    }
}
