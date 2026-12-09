<?php

namespace App\Services;

use App\Models\ConvenioEmailTracking;
use App\Models\ConvenioTrackingActivity;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class ConvenioManagementMetricsService
{
    /**
     * Tiempos promedio entre las etapas del proceso de firma, en horas.
     *
     * @param  Builder<ConvenioEmailTracking>  $baseQuery
     * @return array<string, array{average_hours: float|null, count: int}>
     */
    public function processTimes(Builder $baseQuery): array
    {
        return [
            'envio_a_firma_afiliado' => $this->averageHoursBetween($baseQuery, 'enviado_at', 'firmado_afiliado_at'),
            'firma_afiliado_a_firma_presidente' => $this->averageHoursBetween($baseQuery, 'firmado_afiliado_at', 'firmado_presidente_at'),
            'firma_presidente_a_completado' => $this->averageHoursBetween($baseQuery, 'firmado_presidente_at', 'completed_at'),
            'envio_a_completado' => $this->averageHoursBetween($baseQuery, 'enviado_at', 'completed_at'),
        ];
    }

    /**
     * Trabajo de gestión hecho por cada usuario sobre los convenios del filtro.
     *
     * @param  Builder<ConvenioEmailTracking>  $baseQuery
     * @return array{
     *     users: list<array{
     *         user: array{id: int, name: string, email: string},
     *         generated: int,
     *         president_sign_requested: int,
     *         completed: int,
     *         completed_individual: int,
     *         completed_bulk: int,
     *         review_rejected: int,
     *         average_review_hours: float|null,
     *         last_activity_at: string|null
     *     }>,
     *     president_sign_batches: int,
     *     average_batch_size: float|null,
     *     activity_tracking_since: string|null
     * }
     */
    public function management(Builder $baseQuery): array
    {
        $rows = [];

        $this->mergeCounts($rows, 'generated', $this->countByColumn($baseQuery, 'generated_by_user_id'));
        $this->mergeCounts($rows, 'president_sign_requested', $this->countByColumn($baseQuery, 'president_sign_requested_by_user_id'));
        $this->mergeCounts(
            $rows,
            'completed',
            $this->countByColumn(
                (clone $baseQuery)->where('signing_estado', ConvenioEmailTracking::SIGNING_COMPLETADO),
                'completed_by_user_id',
            ),
        );

        $reviewTimes = (clone $baseQuery)
            ->where('signing_estado', ConvenioEmailTracking::SIGNING_COMPLETADO)
            ->whereNotNull('completed_by_user_id')
            ->whereNotNull('firmado_presidente_at')
            ->whereNotNull('completed_at')
            ->whereColumn('completed_at', '>=', 'firmado_presidente_at')
            ->selectRaw('completed_by_user_id as user_id, AVG(TIMESTAMPDIFF(MINUTE, firmado_presidente_at, completed_at)) as average_minutes')
            ->groupBy('completed_by_user_id')
            ->toBase()
            ->get();

        foreach ($reviewTimes as $reviewTime) {
            $userId = (int) $reviewTime->user_id;
            $this->ensureRow($rows, $userId);
            $rows[$userId]['average_review_hours'] = round(((float) $reviewTime->average_minutes) / 60, 1);
        }

        $activityRows = ConvenioTrackingActivity::query()
            ->whereIn('convenio_email_tracking_id', (clone $baseQuery)->select('id'))
            ->whereNotNull('user_id')
            ->selectRaw('user_id, action, source, COUNT(*) as total, MAX(created_at) as last_at')
            ->groupBy('user_id', 'action', 'source')
            ->toBase()
            ->get();

        foreach ($activityRows as $activityRow) {
            $userId = (int) $activityRow->user_id;
            $this->ensureRow($rows, $userId);
            $total = (int) $activityRow->total;

            if ($activityRow->action === ConvenioTrackingActivity::ACTION_COMPLETED) {
                $key = $activityRow->source === ConvenioTrackingActivity::SOURCE_WEB_BULK
                    ? 'completed_bulk'
                    : 'completed_individual';
                $rows[$userId][$key] += $total;
            }

            if ($activityRow->action === ConvenioTrackingActivity::ACTION_REVIEW_REJECTED) {
                $rows[$userId]['review_rejected'] += $total;
            }

            $lastAt = $activityRow->last_at ? Carbon::parse($activityRow->last_at) : null;
            $currentLast = $rows[$userId]['last_activity_at'];
            if ($lastAt !== null && ($currentLast === null || $lastAt->gt($currentLast))) {
                $rows[$userId]['last_activity_at'] = $lastAt;
            }
        }

        $users = User::query()
            ->whereIn('id', array_keys($rows))
            ->get(['id', 'name', 'email'])
            ->keyBy('id');

        $userRows = collect($rows)
            ->filter(fn (array $row, int $userId): bool => $users->has($userId))
            ->map(function (array $row, int $userId) use ($users): array {
                $user = $users->get($userId);

                return array_merge($row, [
                    'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
                    'last_activity_at' => $row['last_activity_at']?->toIso8601String(),
                ]);
            })
            ->sortByDesc(fn (array $row): int => $row['completed'] + $row['president_sign_requested'] + $row['generated'] + $row['review_rejected'])
            ->values()
            ->all();

        $batchSizes = (clone $baseQuery)
            ->whereNotNull('president_sign_batch_id')
            ->selectRaw('president_sign_batch_id, COUNT(*) as total')
            ->groupBy('president_sign_batch_id')
            ->toBase()
            ->pluck('total');

        $activitySince = ConvenioTrackingActivity::query()->min('created_at');

        return [
            'users' => $userRows,
            'president_sign_batches' => $batchSizes->count(),
            'average_batch_size' => $batchSizes->isNotEmpty() ? round((float) $batchSizes->avg(), 1) : null,
            'activity_tracking_since' => $activitySince ? Carbon::parse($activitySince)->toIso8601String() : null,
        ];
    }

    /**
     * @param  Builder<ConvenioEmailTracking>  $baseQuery
     * @return array{average_hours: float|null, count: int}
     */
    private function averageHoursBetween(Builder $baseQuery, string $fromColumn, string $toColumn): array
    {
        $row = (clone $baseQuery)
            ->whereNotNull($fromColumn)
            ->whereNotNull($toColumn)
            ->whereColumn($toColumn, '>=', $fromColumn)
            ->selectRaw("COUNT(*) as total, AVG(TIMESTAMPDIFF(MINUTE, {$fromColumn}, {$toColumn})) as average_minutes")
            ->toBase()
            ->first();

        $count = (int) ($row->total ?? 0);

        return [
            'average_hours' => $count > 0 ? round(((float) $row->average_minutes) / 60, 1) : null,
            'count' => $count,
        ];
    }

    /**
     * @param  Builder<ConvenioEmailTracking>  $query
     * @return array<int, int>
     */
    private function countByColumn(Builder $query, string $column): array
    {
        return (clone $query)
            ->whereNotNull($column)
            ->selectRaw("{$column} as user_id, COUNT(*) as total")
            ->groupBy($column)
            ->toBase()
            ->pluck('total', 'user_id')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, int>  $counts
     */
    private function mergeCounts(array &$rows, string $key, array $counts): void
    {
        foreach ($counts as $userId => $total) {
            $this->ensureRow($rows, (int) $userId);
            $rows[(int) $userId][$key] = $total;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function ensureRow(array &$rows, int $userId): void
    {
        $rows[$userId] ??= [
            'generated' => 0,
            'president_sign_requested' => 0,
            'completed' => 0,
            'completed_individual' => 0,
            'completed_bulk' => 0,
            'review_rejected' => 0,
            'average_review_hours' => null,
            'last_activity_at' => null,
        ];
    }
}
