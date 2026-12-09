<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Constants\RequestStatuses;
use App\Constants\RequestTypes;
use App\Models\RequestForm;
use App\Models\RequestResponse;
use App\Models\RequestResponseAttachment;
use App\Models\RequestStatusLog;

class RequestsSection extends AbstractSection
{
    public function key(): string
    {
        return 'requests';
    }

    protected function build(array $results): array
    {
        if (! $this->hasTables('request_forms')) {
            return ['available' => false];
        }

        $base = $this->inPeriod(RequestForm::query(), 'created_at');
        $total = (clone $base)->count();
        $byStatus = $this->countBy($base, 'status');
        $completed = $byStatus[RequestStatuses::COMPLETED] ?? 0;
        $rejected = $byStatus[RequestStatuses::REJECTED] ?? 0;

        $byType = [];
        $byTypeMonth = [];
        $processingByType = [];
        foreach ($this->countBy($base, 'request_type') as $type => $count) {
            $typeQuery = (clone $base)->where('request_type', $type);
            $byType[] = [
                'type' => $type,
                'label' => $this->typeLabel($type),
                'count' => $count,
                'percentage' => $this->percentage($count, $total),
            ];
            $byTypeMonth[$type] = $this->monthly($typeQuery, 'created_at');
            $processingByType[$type] = array_merge(
                ['label' => $this->typeLabel($type)],
                $this->durationBetween($typeQuery, 'created_at', 'processed_at'),
            );
        }

        $subtypes = (clone $base)
            ->where('request_type', RequestTypes::VERIFICACION_PAGOS)
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.solicitudRelacionadaCon')) as subtype, COUNT(*) as total")
            ->groupBy('subtype')
            ->orderByDesc('total')
            ->toBase()
            ->pluck('total', 'subtype')
            ->mapWithKeys(fn ($count, $subtype): array => [($subtype ?: '(sin subtipo)') => (int) $count])
            ->all();

        return [
            'available' => true,
            'total' => $total,
            'by_month' => $this->monthly(RequestForm::query(), 'created_at'),
            'by_status' => $byStatus,
            'by_type' => $byType,
            'by_type_month' => $byTypeMonth,
            'verificacion_pagos_subtypes' => $subtypes,
            'completion_rate' => $this->percentage($completed, $total),
            'rejection_rate' => $this->percentage($rejected, $total),
            'top_rejection_reasons' => $this->countBy(
                (clone $base)->where('status', RequestStatuses::REJECTED)->whereNotNull('rejection_reason'),
                'rejection_reason',
                10,
            ),
            'processing_time' => $this->durationBetween($base, 'created_at', 'processed_at'),
            'processing_time_by_type' => $processingByType,
            'first_response_time' => $this->firstResponseTime(),
            'validated' => (clone $base)->whereNotNull('validated_at')->count(),
            'responses' => $this->responses(),
            'status_changes' => $this->hasTables('request_status_logs')
                ? $this->inPeriod(RequestStatusLog::query(), 'created_at')->count()
                : null,
            'open_backlog' => $this->openBacklog(),
            'unique_affiliates' => (clone $base)->distinct()->count('document_number'),
            'top_affiliates' => $this->topAffiliates($base, $total),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function firstResponseTime(): array
    {
        if (! $this->hasTables('request_responses')) {
            return $this->stats([]);
        }

        $firstResponses = RequestResponse::query()
            ->selectRaw('request_form_id, MIN(created_at) as first_response_at')
            ->groupBy('request_form_id');

        $minutes = $this->inPeriod(RequestForm::query(), 'request_forms.created_at')
            ->joinSub($firstResponses, 'first_responses', 'first_responses.request_form_id', '=', 'request_forms.id')
            ->whereColumn('first_responses.first_response_at', '>=', 'request_forms.created_at')
            ->selectRaw('TIMESTAMPDIFF(MINUTE, request_forms.created_at, first_responses.first_response_at) as minutes')
            ->toBase()
            ->pluck('minutes')
            ->map(fn ($value): float => ((int) $value) / 60)
            ->all();

        return $this->stats($minutes);
    }

    /**
     * @return array{total: int, with_attachments: int}|null
     */
    private function responses(): ?array
    {
        if (! $this->hasTables('request_responses')) {
            return null;
        }

        $responses = $this->inPeriod(RequestResponse::query(), 'created_at');

        return [
            'total' => (clone $responses)->count(),
            'with_attachments' => $this->hasTables('request_response_attachments')
                ? RequestResponseAttachment::query()
                    ->whereIn('request_response_id', (clone $responses)->select('id'))
                    ->distinct()
                    ->count('request_response_id')
                : 0,
        ];
    }

    /**
     * Solicitudes abiertas hoy, por antigüedad (sin importar el período).
     *
     * @return array{open: int, older_than_7_days: int, older_than_30_days: int}
     */
    private function openBacklog(): array
    {
        $open = RequestForm::query()->whereIn('status', [RequestStatuses::PENDING, RequestStatuses::IN_REVIEW]);

        return [
            'open' => (clone $open)->count(),
            'older_than_7_days' => (clone $open)->where('created_at', '<', now()->subDays(7))->count(),
            'older_than_30_days' => (clone $open)->where('created_at', '<', now()->subDays(30))->count(),
        ];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<RequestForm>  $base
     * @return list<array{document_number: string, name: string, count: int, percentage: float}>
     */
    private function topAffiliates($base, int $total): array
    {
        $top = (clone $base)
            ->selectRaw("document_number, COUNT(*) as total, MAX(CONCAT_WS(' ', name, last_name)) as full_name")
            ->groupBy('document_number')
            ->orderByDesc('total')
            ->limit(10)
            ->toBase()
            ->get();

        return $top->map(fn ($row): array => [
            'document_number' => (string) $row->document_number,
            'name' => trim((string) $row->full_name),
            'count' => (int) $row->total,
            'percentage' => $this->percentage((int) $row->total, $total),
        ])->all();
    }

    private function typeLabel(string $type): string
    {
        return (new RequestForm(['request_type' => $type]))->translated_request_type ?? $type;
    }
}
