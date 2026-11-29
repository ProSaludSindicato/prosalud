<?php

namespace App\Services\Habilitation;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Sincronización completa de afiliados y vencimientos desde ProSanet, con el registro de la última ejecución.
 *
 * La ejecuta el programador cada día y, cuando hace falta, un usuario de Talento Humano desde el panel.
 */
class HabilitationFullSyncService
{
    public const TRIGGER_SCHEDULED = 'scheduled';

    public const TRIGGER_MANUAL = 'manual';

    public const STATUS_NEVER = 'never';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    /**
     * Minutos tras los cuales una sincronización en curso se considera abandonada (p. ej. si el worker se reinició).
     */
    private const STALE_AFTER_MINUTES = 30;

    private const CACHE_KEY = 'habilitation:full-sync:status';

    public function __construct(private HabilitationReminderService $reminders) {}

    /**
     * @return array{status: string, trigger: ?string, requested_by: ?string, started_at: ?string, finished_at: ?string, affiliates: ?int, expirations: ?int, error: ?string}
     */
    public function status(): array
    {
        return array_merge([
            'status' => self::STATUS_NEVER,
            'trigger' => null,
            'requested_by' => null,
            'started_at' => null,
            'finished_at' => null,
            'affiliates' => null,
            'expirations' => null,
            'error' => null,
        ], Cache::get(self::CACHE_KEY, []));
    }

    public function isInProgress(): bool
    {
        $status = $this->status();

        return in_array($status['status'], [self::STATUS_QUEUED, self::STATUS_RUNNING], true)
            && $status['started_at'] !== null
            && now()->subMinutes(self::STALE_AFTER_MINUTES)->lt($status['started_at']);
    }

    public function markQueued(string $requestedBy): void
    {
        $this->record([
            'status' => self::STATUS_QUEUED,
            'trigger' => self::TRIGGER_MANUAL,
            'requested_by' => $requestedBy,
            'started_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @return array{affiliates: int, synced: int, removed: int}
     */
    public function run(string $trigger, ?string $requestedBy = null): array
    {
        $startedAt = now()->toIso8601String();
        $this->record(['status' => self::STATUS_RUNNING, 'trigger' => $trigger, 'requested_by' => $requestedBy, 'started_at' => $startedAt]);

        try {
            $result = $this->reminders->syncExpirations();
        } catch (\Throwable $exception) {
            $this->record([
                'status' => self::STATUS_FAILED,
                'trigger' => $trigger,
                'requested_by' => $requestedBy,
                'started_at' => $startedAt,
                'finished_at' => now()->toIso8601String(),
                'error' => Str::limit($exception->getMessage(), 300),
            ]);

            throw $exception;
        }

        $this->record([
            'status' => self::STATUS_COMPLETED,
            'trigger' => $trigger,
            'requested_by' => $requestedBy,
            'started_at' => $startedAt,
            'finished_at' => now()->toIso8601String(),
            'affiliates' => $result['affiliates'],
            'expirations' => $result['synced'],
        ]);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function record(array $status): void
    {
        Cache::forever(self::CACHE_KEY, $status);
    }
}
