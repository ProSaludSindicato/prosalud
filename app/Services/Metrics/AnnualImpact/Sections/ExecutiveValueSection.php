<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

/**
 * Cifras para gerencia: adopción, crecimiento, eficiencia, ahorro y confianza.
 */
class ExecutiveValueSection extends AbstractSection
{
    public function key(): string
    {
        return 'executive_value';
    }

    protected function build(array $results): array
    {
        $growth = $this->growth(data_get($results, 'overview.activity_by_month', []));

        $axes = [
            'adoption' => [
                'unique_affiliates' => data_get($results, 'overview.unique_affiliates'),
                'affiliate_reach_percentage' => data_get($results, 'overview.affiliate_reach_percentage'),
                'returning_affiliates' => data_get($results, 'overview.returning_affiliates'),
                'returning_share' => data_get($results, 'overview.returning_share'),
                'affiliates_by_modules_used' => data_get($results, 'overview.affiliates_by_modules_used'),
                'active_affiliates_by_month' => data_get($results, 'overview.active_affiliates_by_month'),
                'staff_with_activity' => data_get($results, 'staff.staff_with_activity'),
                'staff_adoption_rate' => data_get($results, 'staff.staff_adoption_rate'),
            ],
            'growth' => array_merge($growth, [
                'module_timeline' => data_get($results, 'overview.module_timeline', []),
                'modules_in_use' => count(data_get($results, 'overview.module_timeline', [])),
            ]),
            'efficiency' => [
                'requests_median_hours_by_quarter' => $this->medianByQuarter($results, 'requests.processing_time.by_quarter'),
                'requests_trend' => $this->trend($results, 'requests.processing_time.by_quarter'),
                'convenio_signature_median_hours_by_quarter' => $this->medianByQuarter($results, 'convenios.time_to_affiliate_signature.by_quarter'),
                'convenio_signature_trend' => $this->trend($results, 'convenios.time_to_affiliate_signature.by_quarter'),
                'automatic_certificates' => data_get($results, 'certificates.total'),
                'automatic_certificates_share' => data_get($results, 'certificates.automatic_share'),
                'outside_business_hours_share' => data_get($results, 'overview.outside_business_hours_share'),
                'self_service_transactions' => data_get($results, 'overview.self_service_transactions'),
            ],
            'investment' => [
                'measured' => data_get($results, 'time_saved.investment'),
                'digital_transactions' => data_get($results, 'time_saved.totals.transactions'),
                'paperless_documents' => data_get($results, 'time_saved.paper'),
                'estimated_scenario' => data_get($results, 'time_saved.estimated')
                    ? collect(data_get($results, 'time_saved.return_on_investment', []))->except('cumulative_value_by_month')->all()
                    : null,
            ],
            'trust' => [
                'convenio_satisfaction_average' => data_get($results, 'convenios.satisfaction.average_score'),
                'convenio_satisfied_share' => data_get($results, 'convenios.satisfaction.satisfied_share'),
                'convenio_email_success_rate' => data_get($results, 'convenios.email_success_rate'),
                'chatbot_positive_rate' => data_get($results, 'chatbot.feedback.positive_rate'),
                'elections_votes' => data_get($results, 'elections.total_votes'),
                'assemblies_held' => data_get($results, 'assemblies.totals.assemblies'),
            ],
        ];

        return [
            'available' => true,
            'axes' => $axes,
            'headline_kpis' => $this->headlineKpis($results, $growth),
        ];
    }

    /**
     * Compara los primeros tres meses con actividad contra los últimos tres meses completos.
     *
     * @param  array<string, int|float>  $activity
     * @return array<string, mixed>
     */
    private function growth(array $activity): array
    {
        $activeMonths = array_filter($activity, fn ($total): bool => $total > 0);
        $firstMonthKey = array_key_first($activeMonths);

        if ($firstMonthKey === null) {
            return ['first_period' => null, 'last_period' => null, 'growth_percentage' => null, 'peak_month' => null];
        }

        $months = array_slice($activity, (int) array_search($firstMonthKey, array_keys($activity), true), null, true);
        if (! $this->period->lastMonthIsComplete() && count($months) > 1) {
            array_pop($months);
        }

        $first = array_slice($months, 0, 3, true);
        $last = array_slice($months, -3, 3, true);
        $firstAverage = array_sum($first) / max(1, count($first));
        $lastAverage = array_sum($last) / max(1, count($last));

        return [
            'first_period' => ['months' => array_keys($first), 'monthly_average' => round($firstAverage, 1)],
            'last_period' => ['months' => array_keys($last), 'monthly_average' => round($lastAverage, 1)],
            'growth_percentage' => $firstAverage > 0 ? round((($lastAverage - $firstAverage) / $firstAverage) * 100, 1) : null,
            'peak_month' => $this->peakMonth($activity),
        ];
    }

    /**
     * @param  array<string, mixed>  $results
     * @return array<string, float|null>
     */
    private function medianByQuarter(array $results, string $path): array
    {
        return collect(data_get($results, $path, []))
            ->map(fn (array $quarter): ?float => $quarter['median_hours'])
            ->all();
    }

    /**
     * Variación de la mediana entre el primer y el último trimestre con datos (negativo = más rápido).
     *
     * @param  array<string, mixed>  $results
     * @return array{first_quarter: string, first_median_hours: float, last_quarter: string, last_median_hours: float, change_percentage: float|null}|null
     */
    private function trend(array $results, string $path): ?array
    {
        $quarters = array_filter($this->medianByQuarter($results, $path), fn ($median): bool => $median !== null);

        if (count($quarters) < 2) {
            return null;
        }

        $firstKey = array_key_first($quarters);
        $lastKey = array_key_last($quarters);

        return [
            'first_quarter' => $firstKey,
            'first_median_hours' => $quarters[$firstKey],
            'last_quarter' => $lastKey,
            'last_median_hours' => $quarters[$lastKey],
            'change_percentage' => $quarters[$firstKey] > 0
                ? round((($quarters[$lastKey] - $quarters[$firstKey]) / $quarters[$firstKey]) * 100, 1)
                : null,
        ];
    }

    /**
     * Cifras listas para citar en el informe, con una frase en lenguaje gerencial.
     *
     * @param  array<string, mixed>  $results
     * @param  array<string, mixed>  $growth
     * @return list<array{axis: string, kpi: string, value: int|float|string, phrase: string, source: string}>
     */
    private function headlineKpis(array $results, array $growth): array
    {
        $kpis = [];
        $add = function (string $axis, string $kpi, mixed $value, string $phrase, string $source) use (&$kpis): void {
            if ($value === null || $value === '' || $value === 0 || $value === 0.0) {
                return;
            }

            $kpis[] = ['axis' => $axis, 'kpi' => $kpi, 'value' => $value, 'phrase' => $phrase, 'source' => $source];
        };

        $n = fn (mixed $value, int $decimals = 0): string => number_format((float) $value, $decimals, ',', '.');
        $roi = data_get($results, 'time_saved.return_on_investment', []);

        $add('Adopción', 'Afiliados únicos atendidos', data_get($results, 'overview.unique_affiliates'),
            $n(data_get($results, 'overview.unique_affiliates')).' afiliados distintos usaron la plataforma.', 'overview.unique_affiliates');
        $reach = data_get($results, 'overview.affiliate_reach_percentage');
        if ($reach !== null && $reach <= 100) {
            $add('Adopción', 'Cobertura de la base de afiliados (%)', $reach,
                'La plataforma llegó al '.$n($reach, 1).' % de los afiliados.', 'overview.affiliate_reach_percentage');
        } elseif ($reach !== null) {
            $newEntries = (int) data_get($results, 'surveys.socio_demographic.by_type.new_entry', 0);
            $add('Adopción', 'Personas atendidas frente a la base actual', data_get($results, 'overview.affiliate_base'),
                $n(data_get($results, 'overview.unique_affiliates')).' personas distintas usaron la plataforma, más que los ~'
                .$n(data_get($results, 'overview.affiliate_base')).' afiliados actuales, porque la base rota durante el año'
                .($newEntries > 0 ? ' ('.$n($newEntries).' encuestas de nuevo ingreso).' : '.'), 'overview.unique_affiliates');
        }
        $add('Adopción', 'Afiliados que volvieron (%)', data_get($results, 'overview.returning_share'),
            $n(data_get($results, 'overview.returning_share'), 1).' % de los afiliados volvió a usarla en más de un mes.', 'overview.returning_share');
        $add('Adopción', 'Funcionarios que usan el panel', data_get($results, 'staff.staff_with_activity'),
            $n(data_get($results, 'staff.staff_with_activity')).' funcionarios gestionaron trámites desde el panel.', 'staff.staff_with_activity');
        $add('Adopción', 'Trámites y registros digitales', data_get($results, 'overview.total_events'),
            $n(data_get($results, 'overview.total_events')).' trámites y registros pasaron por la plataforma.', 'overview.total_events');

        $add('Crecimiento', 'Módulos en uso', count(data_get($results, 'overview.module_timeline', [])),
            count(data_get($results, 'overview.module_timeline', [])).' procesos de ProSalud operan hoy en la plataforma.', 'overview.module_timeline');
        $add('Crecimiento', 'Crecimiento del uso mensual (%)', $growth['growth_percentage'] ?? null,
            'El uso mensual de los últimos tres meses es '.$n(abs($growth['growth_percentage'] ?? 0), 1).' % '
            .(($growth['growth_percentage'] ?? 0) >= 0 ? 'mayor' : 'menor').' que el de los primeros tres meses.', 'executive_value.axes.growth');
        $add('Crecimiento', 'Mes de mayor uso', $growth['peak_month']['month'] ?? null,
            'El mes de mayor uso fue '.($growth['peak_month']['month'] ?? '').' con '.$n($growth['peak_month']['total'] ?? 0).' registros.', 'overview.activity_by_month');

        $add('Eficiencia', 'Certificados generados automáticamente', data_get($results, 'certificates.total'),
            $n(data_get($results, 'certificates.total')).' certificados entregados sin intervención de un funcionario.', 'certificates.total');
        $add('Eficiencia', 'Convenios firmados digitalmente', data_get($results, 'convenios.totals.signed_by_affiliate'),
            $n(data_get($results, 'convenios.totals.signed_by_affiliate')).' convenios firmados en línea, sin imprimir ni escanear.', 'convenios.totals.signed_by_affiliate');
        $add('Eficiencia', 'Mediana de horas para firmar un convenio', data_get($results, 'convenios.time_to_affiliate_signature.median_hours'),
            'La mitad de los afiliados firma su convenio en menos de '.$n(data_get($results, 'convenios.time_to_affiliate_signature.median_hours'), 1).' horas.', 'convenios.time_to_affiliate_signature');
        $add('Eficiencia', 'Trámites fuera del horario de oficina (%)', data_get($results, 'overview.outside_business_hours_share'),
            $n(data_get($results, 'overview.outside_business_hours_share'), 1).' % de los trámites se hizo de noche o en fin de semana.', 'overview.outside_business_hours_share');
        $add('Eficiencia', 'Solicitudes de afiliados gestionadas', data_get($results, 'requests.total'),
            $n(data_get($results, 'requests.total')).' solicitudes radicadas y respondidas en línea.', 'requests.total');

        $investment = data_get($results, 'time_saved.investment', []);
        $add('Inversión', 'Inversión total (COP)', $investment['total_cop'] ?? null,
            'Inversión total en la plataforma: $'.$n($investment['total_cop'] ?? 0).'.', 'time_saved.investment.total_cop');
        $add('Inversión', 'Costo por trámite o registro digital (COP)', $investment['cost_per_transaction_cop'] ?? null,
            'Cada trámite o registro digital costó cerca de $'.$n($investment['cost_per_transaction_cop'] ?? 0).' de la inversión.', 'time_saved.investment.cost_per_transaction_cop');
        $add('Inversión', 'Costo por afiliado atendido (COP)', $investment['cost_per_affiliate_served_cop'] ?? null,
            'La inversión equivale a $'.$n($investment['cost_per_affiliate_served_cop'] ?? 0).' por cada afiliado que usó la plataforma.', 'time_saved.investment.cost_per_affiliate_served_cop');
        $add('Inversión', 'Costo mensual por afiliado (COP)', $investment['cost_per_affiliate_in_base_per_month_cop'] ?? null,
            'Repartida entre todos los afiliados, la plataforma cuesta cerca de $'.$n($investment['cost_per_affiliate_in_base_per_month_cop'] ?? 0)
            .' por afiliado al mes ('.$n($investment['months_in_operation'] ?? 0).' meses en operación).', 'time_saved.investment.cost_per_affiliate_in_base_per_month_cop');
        $add('Inversión', 'Documentos sin imprimir', data_get($results, 'time_saved.paper.total_sheets'),
            $n(data_get($results, 'time_saved.paper.total_sheets')).' documentos se firmaron o generaron sin papel.', 'time_saved.paper');

        if (data_get($results, 'time_saved.estimated')) {
            $add('Escenario estimado', 'Horas de trabajo ahorradas (estimado)', data_get($results, 'time_saved.totals.hours_saved'),
                'Con los supuestos de tiempo configurados, se habrían ahorrado cerca de '.$n(data_get($results, 'time_saved.totals.hours_saved')).' horas.', 'time_saved.totals.hours_saved');
            $add('Escenario estimado', 'Retorno de la inversión (estimado, %)', $roi['roi_percentage'] ?? null,
                'Retorno estimado con los supuestos configurados: '.$n($roi['roi_percentage'] ?? 0, 1).' %.', 'time_saved.return_on_investment.roi_percentage');
        }

        $add('Confianza', 'Satisfacción en la firma de convenios (1-5)', data_get($results, 'convenios.satisfaction.average_score'),
            'Los afiliados califican la firma digital con '.$n(data_get($results, 'convenios.satisfaction.average_score'), 1).' de 5.', 'convenios.satisfaction');
        $add('Confianza', 'Envíos de convenios exitosos (%)', data_get($results, 'convenios.email_success_rate'),
            $n(data_get($results, 'convenios.email_success_rate'), 1).' % de los convenios llegó al correo del afiliado.', 'convenios.email_success_rate');
        $add('Confianza', 'Votos electrónicos', data_get($results, 'elections.total_votes'),
            $n(data_get($results, 'elections.total_votes')).' votos de delegados emitidos en línea, con control de voto único.', 'elections.total_votes');
        $add('Confianza', 'Asambleas digitales', data_get($results, 'assemblies.totals.assemblies'),
            $n(data_get($results, 'assemblies.totals.assemblies')).' asambleas con asistencia y votación en vivo desde la plataforma.', 'assemblies.totals');
        $add('Confianza', 'Respuestas útiles del chatbot (%)', data_get($results, 'chatbot.feedback.positive_rate'),
            $n(data_get($results, 'chatbot.feedback.positive_rate'), 1).' % de las calificaciones del chatbot fueron positivas.', 'chatbot.feedback');

        return $kpis;
    }
}
