<?php

namespace App\Models;

use App\Enums\HabilitationDocumentKind;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HabilitationExpiration extends Model
{
    /** @use HasFactory<\Database\Factories\HabilitationExpirationFactory> */
    use HasFactory;

    protected $fillable = [
        'document_type',
        'document_number',
        'full_name',
        'email',
        'kind',
        'item_name',
        'expires_at',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => HabilitationDocumentKind::class,
            'expires_at' => 'date',
            'synced_at' => 'datetime',
        ];
    }

    public function reminderLogs(): HasMany
    {
        return $this->hasMany(HabilitationReminderLog::class);
    }
}
