<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HabilitationReminderLog extends Model
{
    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STAGE_WEEKLY_DIGEST = 'weekly_digest';

    public const STAGE_MISSING_MONTHLY = 'missing_monthly';

    protected $fillable = [
        'habilitation_expiration_id',
        'stage',
        'recipient',
        'expires_at',
        'status',
        'error',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'date',
            'sent_at' => 'datetime',
        ];
    }

    public function expiration(): BelongsTo
    {
        return $this->belongsTo(HabilitationExpiration::class, 'habilitation_expiration_id');
    }
}
