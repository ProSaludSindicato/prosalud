<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Models\SstDeliveryItem;
use App\Models\SstDeliveryRecord;
use App\Models\SstReturnItem;
use App\Models\SstReturnRecord;

class SstSection extends AbstractSection
{
    public function key(): string
    {
        return 'sst';
    }

    protected function build(array $results): array
    {
        if (! $this->hasTables('sst_delivery_records', 'sst_delivery_items')) {
            return ['available' => false];
        }

        $deliveries = $this->inPeriod(SstDeliveryRecord::query(), 'delivered_at');
        $hasReturns = $this->hasTables('sst_return_records', 'sst_return_items');
        $returns = $hasReturns ? $this->inPeriod(SstReturnRecord::query(), 'returned_at') : null;

        $totalDeliveries = (clone $deliveries)->count();
        $totalReturns = $returns ? (clone $returns)->count() : 0;
        $deliveriesByMonth = $this->monthly(SstDeliveryRecord::query(), 'delivered_at');
        $returnsByMonth = $hasReturns ? $this->monthly(SstReturnRecord::query(), 'returned_at') : [];

        $deliveredItems = SstDeliveryItem::query()->whereIn('delivery_id', (clone $deliveries)->select('id'));

        return [
            'available' => true,
            'total_deliveries' => $totalDeliveries,
            'total_returns' => $totalReturns,
            'total_movements' => $totalDeliveries + $totalReturns,
            'by_month' => $this->sumSeries($deliveriesByMonth, $returnsByMonth),
            'deliveries_by_month' => $deliveriesByMonth,
            'returns_by_month' => $returnsByMonth,
            'units_delivered' => (int) (clone $deliveredItems)->sum('quantity'),
            'units_returned' => $returns
                ? (int) SstReturnItem::query()->whereIn('return_id', (clone $returns)->select('id'))->sum('quantity')
                : 0,
            'by_delivery_type' => $this->countBy($deliveries, 'delivery_type'),
            'by_hospital' => $this->countBy($deliveries, 'affiliate_hospital'),
            'by_staff' => $this->countBy($deliveries, 'delivered_by_name'),
            'return_reasons' => $returns ? $this->countBy($returns, 'reason') : [],
            'top_items' => (clone $deliveredItems)
                ->selectRaw('item_name, item_category, SUM(quantity) as units')
                ->groupBy('item_name', 'item_category')
                ->orderByDesc('units')
                ->limit(10)
                ->toBase()
                ->get()
                ->map(fn ($row): array => [
                    'item' => (string) $row->item_name,
                    'category' => (string) $row->item_category,
                    'units' => (int) $row->units,
                ])
                ->all(),
            'unique_affiliates' => (clone $deliveries)->distinct()->count('affiliate_document_number'),
            'digital_signatures' => (clone $deliveries)->whereNotNull('signature_path')->count()
                + ($returns ? (clone $returns)->whereNotNull('signature_path')->count() : 0),
        ];
    }
}
