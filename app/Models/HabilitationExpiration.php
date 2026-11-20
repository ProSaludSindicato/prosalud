<?php

namespace App\Models;

use App\Enums\HabilitationDocumentKind;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
        'habilitation_course_type_id',
        'item_name',
        'issued_at',
        'expires_at',
        'has_registered_expiration',
        'source_status',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => HabilitationDocumentKind::class,
            'issued_at' => 'date',
            'expires_at' => 'date',
            'has_registered_expiration' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    public function courseType(): BelongsTo
    {
        return $this->belongsTo(HabilitationCourseType::class, 'habilitation_course_type_id');
    }

    public function reminderLogs(): HasMany
    {
        return $this->hasMany(HabilitationReminderLog::class);
    }
}
