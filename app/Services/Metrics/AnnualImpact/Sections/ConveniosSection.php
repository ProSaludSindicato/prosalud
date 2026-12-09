<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Models\ConvenioEmailTracking;
use App\Models\ConvenioPresidentSignBatch;
use App\Services\ConvenioManagementMetricsService;

class ConveniosSection extends AbstractSection
{
    public function __construct(private readonly ConvenioManagementMetricsService $managementMetrics) {}

    public function key(): string
    {
        return 'convenios';
    }

    protected function build(array $results): array
    {
        if (! $this->hasTables('convenio_email_tracking')) {
            return ['available' => false];
        }

        $real = ConvenioEmailTracking::query()->real();
        $base = $this->inPeriod($real, 'created_at');
        $generated = (clone $base)->count();

        $totals = [
            'generated' => $generated,
            'sent' => $this->inPeriod($real, 'enviado_at')->count(),
            'signed_by_affiliate' => $this->inPeriod($real, 'firmado_afiliado_at')->count(),
            'president_signed' => $this->inPeriod($real, 'firmado_presidente_at')->count(),
            'completed' => $this->inPeriod($real, 'completed_at')->count(),
            'rejected' => $this->inPeriod($real, 'rechazado_at')->count(),
            'email_failed' => (clone $base)->where('estado', 'fallido')->count(),
            'resends' => (clone $base)->whereNotNull('parent_tracking_id')->count(),
        ];

        $signed = $this->inPeriod($real, 'firmado_afiliado_at');
        $rated = (clone $base)->whereNotNull('signing_satisfaction_score');
        $ratingCount = (clone $rated)->count();

        return [
            'available' => true,
            'totals' => $totals,
            'by_month' => $this->monthly($real, 'created_at'),
            'funnel_by_month' => [
                'generated' => $this->monthly($real, 'created_at'),
                'sent' => $this->monthly($real, 'enviado_at'),
                'signed_by_affiliate' => $this->monthly($real, 'firmado_afiliado_at'),
                'president_signed' => $this->monthly($real, 'firmado_presidente_at'),
                'completed' => $this->monthly($real, 'completed_at'),
            ],
            'signing_rate' => $this->percentage($totals['signed_by_affiliate'], $totals['sent']),
            'email_success_rate' => $this->percentage($generated - $totals['email_failed'], $generated),
            'by_signing_state' => $this->countBy($base, 'signing_estado', null, '(sin firma digital)'),
            'by_email_state' => $this->countBy($base, 'estado'),
            'by_sede' => $this->countBy($base, 'sede'),
            'by_agreement' => $this->countBy($base, 'nombre_convenio', 15),
            'process_times' => $this->managementMetrics->processTimes($base),
            'time_to_affiliate_signature' => $this->durationBetween($base, 'enviado_at', 'firmado_afiliado_at'),
            'time_to_affiliate_signature_buckets' => $this->signatureBuckets($base),
            'time_to_completion' => $this->durationBetween($base, 'enviado_at', 'completed_at'),
            'satisfaction' => [
                'rated' => $ratingCount,
                'average_score' => $ratingCount > 0 ? round((float) (clone $rated)->avg('signing_satisfaction_score'), 2) : null,
                'distribution' => $this->countBy($rated, 'signing_satisfaction_score'),
                'satisfied_share' => $this->percentage((clone $rated)->where('signing_satisfaction_score', '>=', 4)->count(), $ratingCount),
                'low_scores' => (clone $rated)->where('signing_satisfaction_score', '<=', 2)->count(),
            ],
            'top_rejection_reasons' => $this->countBy((clone $base)->whereNotNull('motivo_rechazo'), 'motivo_rechazo', 10),
            'signature_devices' => $this->signatureDevices($signed),
            'pages_signed_digitally' => (int) (clone $signed)->sum('pdf_original_page_count'),
            'unique_affiliates' => (clone $base)->distinct()->count('documento'),
            'president_sign_batches' => $this->presidentBatches(),
            'management' => $this->hasTables('convenio_tracking_activities') ? $this->managementMetrics->management($base) : null,
        ];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<ConvenioEmailTracking>  $base
     * @return array<string, int>
     */
    private function signatureBuckets($base): array
    {
        $row = (clone $base)
            ->whereNotNull('enviado_at')
            ->whereNotNull('firmado_afiliado_at')
            ->whereColumn('firmado_afiliado_at', '>=', 'enviado_at')
            ->selectRaw('
                SUM(TIMESTAMPDIFF(MINUTE, enviado_at, firmado_afiliado_at) < 60) as within_1h,
                SUM(TIMESTAMPDIFF(MINUTE, enviado_at, firmado_afiliado_at) BETWEEN 60 AND 1439) as within_24h,
                SUM(TIMESTAMPDIFF(MINUTE, enviado_at, firmado_afiliado_at) BETWEEN 1440 AND 4319) as within_72h,
                SUM(TIMESTAMPDIFF(MINUTE, enviado_at, firmado_afiliado_at) >= 4320) as more_than_72h
            ')
            ->toBase()
            ->first();

        return [
            'menos_de_1_hora' => (int) ($row->within_1h ?? 0),
            'de_1_a_24_horas' => (int) ($row->within_24h ?? 0),
            'de_1_a_3_dias' => (int) ($row->within_72h ?? 0),
            'mas_de_3_dias' => (int) ($row->more_than_72h ?? 0),
        ];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<ConvenioEmailTracking>  $signed
     * @return array{mobile: int, desktop: int, unknown: int, mobile_share: float}
     */
    private function signatureDevices($signed): array
    {
        $row = (clone $signed)
            ->selectRaw("
                SUM(signed_user_agent REGEXP 'Mobile|Android|iPhone|iPad') as mobile,
                SUM(signed_user_agent IS NOT NULL AND signed_user_agent NOT REGEXP 'Mobile|Android|iPhone|iPad') as desktop,
                SUM(signed_user_agent IS NULL) as unknown_device
            ")
            ->toBase()
            ->first();

        $mobile = (int) ($row->mobile ?? 0);
        $desktop = (int) ($row->desktop ?? 0);

        return [
            'mobile' => $mobile,
            'desktop' => $desktop,
            'unknown' => (int) ($row->unknown_device ?? 0),
            'mobile_share' => $this->percentage($mobile, $mobile + $desktop),
        ];
    }

    /**
     * @return array{batches: int, documents: int, average_size: float|null}|null
     */
    private function presidentBatches(): ?array
    {
        if (! $this->hasTables('convenio_president_sign_batches')) {
            return null;
        }

        $batches = $this->inPeriod(ConvenioPresidentSignBatch::query(), 'created_at');
        $count = (clone $batches)->count();

        return [
            'batches' => $count,
            'documents' => (int) (clone $batches)->sum('total'),
            'average_size' => $count > 0 ? round((float) (clone $batches)->avg('total'), 1) : null,
        ];
    }
}
