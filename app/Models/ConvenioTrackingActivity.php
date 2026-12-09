<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConvenioTrackingActivity extends Model
{
    /** @use HasFactory<\Database\Factories\ConvenioTrackingActivityFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    public const ACTION_PRESIDENT_SIGN_REQUESTED = 'president_sign_requested';

    public const ACTION_PRESIDENT_SIGNED = 'president_signed';

    public const ACTION_PRESIDENT_SIGN_FAILED = 'president_sign_failed';

    public const ACTION_AUTO_COMPLETED = 'auto_completed';

    public const ACTION_COMPLETED = 'completed';

    public const ACTION_COMPLETE_FAILED = 'complete_failed';

    public const ACTION_REVIEW_REJECTED = 'review_rejected';

    public const ACTION_COMPLETED_BY_COMMAND = 'completed_by_command';

    public const SOURCE_WEB = 'web';

    public const SOURCE_WEB_BULK = 'web_bulk';

    public const SOURCE_QUEUE = 'queue';

    public const SOURCE_CONSOLE = 'console';

    protected $fillable = [
        'convenio_email_tracking_id',
        'user_id',
        'president_sign_batch_id',
        'action',
        'source',
        'from_estado',
        'to_estado',
        'ip_address',
        'user_agent',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function tracking(): BelongsTo
    {
        return $this->belongsTo(ConvenioEmailTracking::class, 'convenio_email_tracking_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function actionLabel(string $action): string
    {
        return match ($action) {
            self::ACTION_PRESIDENT_SIGN_REQUESTED => 'Solicitó la firma del presidente',
            self::ACTION_PRESIDENT_SIGNED => 'Firma del presidente aplicada (pendiente de revisión)',
            self::ACTION_PRESIDENT_SIGN_FAILED => 'Falló la firma del presidente',
            self::ACTION_AUTO_COMPLETED => 'Completado automáticamente (sin revisión)',
            self::ACTION_COMPLETED => 'Completó la revisión',
            self::ACTION_COMPLETE_FAILED => 'Intentó completar, pero falló el correo',
            self::ACTION_REVIEW_REJECTED => 'Rechazó en revisión',
            self::ACTION_COMPLETED_BY_COMMAND => 'Completado por comando de consola',
            default => 'Actividad',
        };
    }

    public static function sourceLabel(string $source): string
    {
        return match ($source) {
            self::SOURCE_WEB => 'Plataforma (individual)',
            self::SOURCE_WEB_BULK => 'Plataforma (en bloque)',
            self::SOURCE_QUEUE => 'Proceso automático',
            self::SOURCE_CONSOLE => 'Consola del servidor',
            default => $source,
        };
    }

    /**
     * @return array{id: int, action: string, label: string, source: string, source_label: string, from_estado: string|null, to_estado: string|null, user: array{id: int, name: string, email: string}|null, president_sign_batch_id: int|null, ip_address: string|null, user_agent: string|null, metadata: array<string, mixed>|null, created_at: string|null}
     */
    public function toTimelinePayload(): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action,
            'label' => self::actionLabel($this->action),
            'source' => $this->source,
            'source_label' => self::sourceLabel($this->source),
            'from_estado' => $this->from_estado,
            'to_estado' => $this->to_estado,
            'user' => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'email' => $this->user->email,
            ] : null,
            'president_sign_batch_id' => $this->president_sign_batch_id,
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
            'metadata' => $this->metadata,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
