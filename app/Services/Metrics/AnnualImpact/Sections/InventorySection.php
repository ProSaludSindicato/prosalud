<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Models\HospitalRequest;
use App\Models\HospitalRequestTimeline;
use App\Models\InventoryEntry;
use App\Models\InventoryProduct;
use App\Models\InventoryStockMovement;
use App\Models\InventoryVariant;
use App\Models\InventoryVariantStock;

class InventorySection extends AbstractSection
{
    public function key(): string
    {
        return 'inventory';
    }

    protected function build(array $results): array
    {
        if (! $this->hasTables('inventory_entries', 'inventory_stock_movements', 'hospital_requests')) {
            return ['available' => false];
        }

        $entries = $this->inPeriod(InventoryEntry::query(), 'received_at');
        $movements = $this->inPeriod(InventoryStockMovement::query(), 'moved_at');
        $hospitalRequests = $this->inPeriod(HospitalRequest::query(), 'created_at');

        $entriesByMonth = $this->monthly(InventoryEntry::query(), 'received_at');
        $hospitalRequestsByMonth = $this->monthly(HospitalRequest::query(), 'created_at');

        $movementsByReason = (clone $movements)
            ->selectRaw('reason, COUNT(*) as movements, SUM(quantity) as units')
            ->groupBy('reason')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($row): array => [
                (string) $row->reason => ['movements' => (int) $row->movements, 'units' => (int) $row->units],
            ])
            ->all();

        return [
            'available' => true,
            'entries' => (clone $entries)->count(),
            'units_received' => (int) (clone $entries)->sum('total_quantity'),
            'entries_by_month' => $entriesByMonth,
            'movements' => (clone $movements)->count(),
            'movements_by_reason' => $movementsByReason,
            'movements_by_month' => $this->monthly(InventoryStockMovement::query(), 'moved_at'),
            'hospital_requests' => (clone $hospitalRequests)->count(),
            'hospital_requests_by_status' => $this->countBy($hospitalRequests, 'status'),
            'hospital_requests_by_hospital' => $this->countBy($hospitalRequests, 'hospital_name'),
            'hospital_requests_by_month' => $hospitalRequestsByMonth,
            'hospital_request_lead_time' => $this->leadTime($hospitalRequests),
            'by_month' => $this->sumSeries($entriesByMonth, $hospitalRequestsByMonth),
            'catalog' => [
                'products' => InventoryProduct::query()->count(),
                'variants' => InventoryVariant::query()->count(),
                'units_in_stock' => $this->hasTables('inventory_variant_stocks')
                    ? (int) InventoryVariantStock::query()->sum('stock')
                    : (int) InventoryVariant::query()->sum('stock'),
                'low_stock_variants' => $this->hasTables('inventory_variant_stocks')
                    ? InventoryVariantStock::query()->where('min_stock', '>', 0)->whereColumn('stock', '<=', 'min_stock')->count()
                    : InventoryVariant::query()->where('min_stock', '>', 0)->whereColumn('stock', '<=', 'min_stock')->count(),
            ],
        ];
    }

    /**
     * Tiempo desde que el hospital crea la solicitud hasta que se marca como entregada.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<HospitalRequest>  $hospitalRequests
     * @return array<string, mixed>
     */
    private function leadTime($hospitalRequests): array
    {
        if (! $this->hasTables('hospital_request_timeline')) {
            return $this->stats([]);
        }

        $deliveredAt = HospitalRequestTimeline::query()
            ->where('status', 'delivered')
            ->selectRaw('hospital_request_id, MIN(`timestamp`) as delivered_at')
            ->groupBy('hospital_request_id');

        $hours = (clone $hospitalRequests)
            ->joinSub($deliveredAt, 'delivered', 'delivered.hospital_request_id', '=', 'hospital_requests.id')
            ->whereColumn('delivered.delivered_at', '>=', 'hospital_requests.created_at')
            ->selectRaw('TIMESTAMPDIFF(MINUTE, hospital_requests.created_at, delivered.delivered_at) as minutes')
            ->toBase()
            ->pluck('minutes')
            ->map(fn ($value): float => ((int) $value) / 60)
            ->all();

        return $this->stats($hours);
    }
}
