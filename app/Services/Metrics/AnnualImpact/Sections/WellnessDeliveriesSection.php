<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Models\User;
use App\Models\WellnessDeliveryRequest;
use App\Models\WellnessDeliveryType;

class WellnessDeliveriesSection extends AbstractSection
{
    public function key(): string
    {
        return 'wellness_deliveries';
    }

    protected function build(array $results): array
    {
        if (! $this->hasTables('wellness_delivery_requests')) {
            return ['available' => false];
        }

        $base = $this->inPeriod(WellnessDeliveryRequest::query(), 'created_at');
        $total = (clone $base)->count();
        $delivered = (clone $base)->where('estado', 'entregado')->count();

        $beneficiaries = 0;
        foreach ((clone $base)->whereNotNull('beneficiarios')->select(['id', 'beneficiarios'])->cursor() as $delivery) {
            $beneficiaries += is_array($delivery->beneficiarios) ? count($delivery->beneficiarios) : 0;
        }

        return [
            'available' => true,
            'total' => $total,
            'delivered' => $delivered,
            'delivery_rate' => $this->percentage($delivered, $total),
            'by_month' => $this->monthly(WellnessDeliveryRequest::query(), 'created_at'),
            'by_status' => $this->countBy($base, 'estado'),
            'by_type' => $this->byType($base),
            'by_hospital' => $this->countBy($base, 'hospital'),
            'by_staff' => $this->byStaff($base),
            'beneficiaries' => $beneficiaries,
            'units_delivered' => (int) (clone $base)->sum('cantidad_entregada'),
            'digital_signatures' => (clone $base)
                ->where(fn ($query) => $query->whereNotNull('firma')->orWhereNotNull('firma_recibido'))
                ->count(),
            'unique_affiliates' => (clone $base)->distinct()->count('documento_afiliado'),
            'campaigns' => $this->hasTables('wellness_delivery_types')
                ? $this->inPeriod(WellnessDeliveryType::query(), 'created_at')->count()
                : 0,
        ];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<WellnessDeliveryRequest>  $base
     * @return array<string, int>
     */
    private function byType($base): array
    {
        $counts = (clone $base)
            ->selectRaw('wellness_delivery_type_id, tipo_entrega_descripcion, COUNT(*) as total')
            ->groupBy('wellness_delivery_type_id', 'tipo_entrega_descripcion')
            ->toBase()
            ->get();

        $names = $this->hasTables('wellness_delivery_types')
            ? WellnessDeliveryType::query()->whereIn('id', $counts->pluck('wellness_delivery_type_id')->filter())->pluck('nombre', 'id')
            : collect();

        $byType = [];
        foreach ($counts as $row) {
            $label = $names->get($row->wellness_delivery_type_id) ?? ($row->tipo_entrega_descripcion ?: '(sin tipo)');
            $byType[$label] = ($byType[$label] ?? 0) + (int) $row->total;
        }

        arsort($byType);

        return $byType;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<WellnessDeliveryRequest>  $base
     * @return array<string, int>
     */
    private function byStaff($base): array
    {
        $counts = (clone $base)
            ->whereNotNull('entregado_por_user_id')
            ->selectRaw('entregado_por_user_id, COUNT(*) as total')
            ->groupBy('entregado_por_user_id')
            ->orderByDesc('total')
            ->toBase()
            ->pluck('total', 'entregado_por_user_id');

        $names = User::query()->whereIn('id', $counts->keys())->pluck('name', 'id');

        return $counts
            ->mapWithKeys(fn ($total, $userId): array => [($names->get($userId) ?? "Usuario #{$userId}") => (int) $total])
            ->all();
    }
}
