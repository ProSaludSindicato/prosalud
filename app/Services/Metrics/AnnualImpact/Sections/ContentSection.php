<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Models\ComfenalcoEvent;

class ContentSection extends AbstractSection
{
    public function key(): string
    {
        return 'content';
    }

    protected function build(array $results): array
    {
        if (! $this->hasTables('comfenalco_events')) {
            return ['available' => false];
        }

        $base = $this->inPeriod(ComfenalcoEvent::query(), 'created_at');

        return [
            'available' => true,
            'total' => (clone $base)->count(),
            'by_month' => $this->monthly(ComfenalcoEvent::query(), 'created_at'),
            'by_category' => $this->countBy($base, 'category'),
            'by_display_size' => $this->countBy($base, 'display_size'),
            'with_registration_link' => (clone $base)->whereNotNull('registration_link')->count(),
            'note' => 'Eventos y publicidad de Comfenalco publicados en el portal. La tabla se recreó en diciembre de 2025.',
        ];
    }
}
