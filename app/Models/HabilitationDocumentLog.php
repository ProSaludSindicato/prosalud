<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HabilitationDocumentLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'habilitation_document_id',
        'action',
        'from_status',
        'to_status',
        'user_id',
        'notes',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(HabilitationDocument::class, 'habilitation_document_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
