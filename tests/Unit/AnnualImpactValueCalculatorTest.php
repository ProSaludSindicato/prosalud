<?php

namespace Tests\Unit;

use App\Services\Metrics\AnnualImpact\ImpactValueCalculator;
use PHPUnit\Framework\TestCase;

class AnnualImpactValueCalculatorTest extends TestCase
{
    /**
     * @return list<array<string, mixed>>
     */
    private function processes(): array
    {
        return [
            ['key' => 'certificados', 'label' => 'Certificados', 'metric' => 'certificates.total', 'monthly_metric' => 'certificates.by_month', 'manual_minutes' => 20, 'digital_minutes' => 0, 'assumption' => 'a'],
            ['key' => 'solicitudes', 'label' => 'Solicitudes', 'metric' => 'requests.total', 'monthly_metric' => 'requests.by_month', 'manual_minutes' => 15, 'digital_minutes' => 5, 'assumption' => 'b'],
            ['key' => 'sin_dato', 'label' => 'Sin dato', 'metric' => 'missing.total', 'manual_minutes' => 10, 'digital_minutes' => 0, 'assumption' => 'c'],
            ['key' => 'negativo', 'label' => 'Más lento digital', 'metric' => 'requests.total', 'manual_minutes' => 1, 'digital_minutes' => 5, 'assumption' => 'd'],
        ];
    }

    public function test_it_converts_counts_into_hours_workdays_and_fte_months(): void
    {
        $results = [
            'certificates' => ['total' => 120, 'by_month' => ['2026-01' => 60, '2026-02' => 60]],
            'requests' => ['total' => 60, 'by_month' => ['2026-01' => 30, '2026-02' => 30]],
        ];

        $timeSaved = (new ImpactValueCalculator)->timeSaved($results, $this->processes(), 8, 160);

        $this->assertEquals(40.0, $timeSaved['processes'][0]['hours_saved']);
        $this->assertEquals(10.0, $timeSaved['processes'][1]['hours_saved']);
        $this->assertSame(0, $timeSaved['processes'][2]['count']);
        $this->assertEquals(0.0, $timeSaved['processes'][3]['hours_saved']);
        $this->assertEquals(50.0, $timeSaved['totals']['hours_saved']);
        $this->assertEquals(6.3, $timeSaved['totals']['workdays_saved']);
        $this->assertEquals(0.3, $timeSaved['totals']['fte_months_saved']);
        $this->assertSame(240, $timeSaved['totals']['transactions']);
        $this->assertEquals(['2026-01' => 25.0, '2026-02' => 25.0], $timeSaved['by_month']);
    }

    public function test_it_computes_return_on_investment_and_payback_month(): void
    {
        $timeSaved = [
            'by_month' => ['2026-01' => 100.0, '2026-02' => 100.0, '2026-03' => 100.0],
            'totals' => ['transactions' => 1000, 'hours_saved' => 300.0],
        ];
        $investment = [['label' => 'Inicial', 'amount_cop' => 3_000_000], ['label' => 'Adicional', 'amount_cop' => 1_000_000]];

        $roi = (new ImpactValueCalculator)->returnOnInvestment($timeSaved, 20_000, $investment);

        $this->assertTrue($roi['available']);
        $this->assertSame(4_000_000, $roi['investment_total_cop']);
        $this->assertSame(6_000_000, $roi['value_generated_cop']);
        $this->assertSame(2_000_000, $roi['net_value_cop']);
        $this->assertEquals(50.0, $roi['roi_percentage']);
        $this->assertEquals(1.5, $roi['value_multiple']);
        $this->assertSame(4_000, $roi['cost_per_transaction_cop']);
        $this->assertSame('2026-02', $roi['payback_month']);
        $this->assertEquals(2.0, $roi['estimated_payback_months']);
        $this->assertSame(['2026-01' => 2_000_000, '2026-02' => 4_000_000, '2026-03' => 6_000_000], $roi['cumulative_value_by_month']);
    }

    public function test_it_leaves_payback_empty_when_investment_is_not_recovered(): void
    {
        $timeSaved = ['by_month' => ['2026-01' => 10.0], 'totals' => ['transactions' => 10, 'hours_saved' => 10.0]];

        $roi = (new ImpactValueCalculator)->returnOnInvestment($timeSaved, 20_000, [['label' => 'Inicial', 'amount_cop' => 46_000_000]]);

        $this->assertNull($roi['payback_month']);
        $this->assertEquals(-99.6, $roi['roi_percentage']);
    }

    public function test_it_skips_money_values_without_an_hourly_cost(): void
    {
        $timeSaved = ['by_month' => [], 'totals' => ['transactions' => 4, 'hours_saved' => 2.0]];

        $roi = (new ImpactValueCalculator)->returnOnInvestment($timeSaved, null, [['label' => 'Inicial', 'amount_cop' => 400]]);

        $this->assertFalse($roi['available']);
        $this->assertSame(100, $roi['cost_per_transaction_cop']);
    }

    public function test_it_measures_investment_without_time_assumptions(): void
    {
        $investment = [['label' => 'Inicial', 'amount_cop' => 36_000_000], ['label' => 'Adicional', 'amount_cop' => 10_000_000]];

        $efficiency = (new ImpactValueCalculator)->investmentEfficiency($investment, 4_600, 920, 1_500, 12);

        $this->assertSame(46_000_000, $efficiency['total_cop']);
        $this->assertSame(3_833_333, $efficiency['cost_per_month_cop']);
        $this->assertSame(10_000, $efficiency['cost_per_transaction_cop']);
        $this->assertSame(50_000, $efficiency['cost_per_affiliate_served_cop']);
        $this->assertSame(30_667, $efficiency['cost_per_affiliate_in_base_cop']);
        $this->assertSame(2_556, $efficiency['cost_per_affiliate_in_base_per_month_cop']);
    }

    public function test_investment_ratios_are_null_without_activity(): void
    {
        $efficiency = (new ImpactValueCalculator)->investmentEfficiency([['label' => 'Inicial', 'amount_cop' => 100]], 0, 0, null, 0);

        $this->assertNull($efficiency['cost_per_transaction_cop']);
        $this->assertNull($efficiency['cost_per_affiliate_served_cop']);
        $this->assertNull($efficiency['cost_per_affiliate_in_base_per_month_cop']);
    }
}
