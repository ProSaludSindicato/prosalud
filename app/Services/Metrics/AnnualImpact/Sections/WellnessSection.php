<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Models\WellnessActivityEvidence;
use App\Models\WellnessActivityRealized;
use App\Models\WellnessEvent;
use App\Models\WellnessEventImage;
use App\Models\WellnessRequest;

class WellnessSection extends AbstractSection
{
    public function key(): string
    {
        return 'wellness';
    }

    protected function build(array $results): array
    {
        if (! $this->hasTables('wellness_requests', 'wellness_events')) {
            return ['available' => false];
        }

        $requests = $this->inPeriod(WellnessRequest::query(), 'created_at');
        $events = $this->inPeriod(WellnessEvent::query(), 'date');
        $requestsByMonth = $this->monthly(WellnessRequest::query(), 'created_at');
        $eventsByMonth = $this->monthly(WellnessEvent::query(), 'date');

        $realized = $this->hasTables('wellness_activity_realized')
            ? $this->inPeriod(WellnessActivityRealized::query(), 'realized_date')
            : null;

        return [
            'available' => true,
            'requests' => [
                'total' => (clone $requests)->count(),
                'by_month' => $requestsByMonth,
                'by_status' => $this->countBy($requests, 'status'),
                'by_cost_center' => $this->countBy($requests, 'cost_center', 15),
                'planned_participants' => (int) (clone $requests)->sum('participant_count'),
                'resolution_time' => $this->durationBetween((clone $requests)->where('status', 'resolved'), 'created_at', 'updated_at'),
                'resolution_time_note' => 'Aproximado: desde la creación hasta la última actualización de las solicitudes resueltas.',
            ],
            'activities_realized' => $realized ? [
                'total' => (clone $realized)->count(),
                'by_month' => $this->monthly(WellnessActivityRealized::query(), 'realized_date'),
                'real_attendees' => (int) (clone $realized)->sum('real_attendees_count'),
                'with_gift' => (clone $realized)->where('gift_delivered', true)->count(),
                'with_attendance_list' => (clone $realized)->whereNotNull('listado_asistencia_path')->count(),
                'published_to_gallery' => (clone $realized)->where('published_to_gallery', true)->count(),
                'evidences' => $this->hasTables('wellness_activity_evidences')
                    ? WellnessActivityEvidence::query()->whereIn('activity_realized_id', (clone $realized)->select('id'))->count()
                    : 0,
            ] : null,
            'gallery_events' => [
                'total' => (clone $events)->count(),
                'visible' => (clone $events)->where('is_visible', true)->count(),
                'by_month' => $eventsByMonth,
                'by_category' => $this->countBy($events, 'category'),
                'attendees' => (int) (clone $events)->sum('attendees'),
                'images' => $this->hasTables('wellness_event_images')
                    ? WellnessEventImage::query()->whereIn('event_id', (clone $events)->select('id'))->count()
                    : 0,
            ],
            'total' => (clone $requests)->count() + (clone $events)->count(),
            'by_month' => $this->sumSeries($requestsByMonth, $eventsByMonth),
        ];
    }
}
