<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HabilitationExportBatch extends Model
{
    protected $fillable = [
        'user_id',
        'documents_count',
        'disk',
        'path',
    ];

    protected function casts(): array
    {
        return [
            'documents_count' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(HabilitationDocument::class, 'export_batch_id');
    }
}
