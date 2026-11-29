<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HabilitationAffiliateSnapshot extends Model
{
    /** @use HasFactory<\Database\Factories\HabilitationAffiliateSnapshotFactory> */
    use HasFactory;

    protected $fillable = [
        'document_type',
        'document_number',
        'full_name',
        'email',
        'hospital',
        'process',
        'has_active_agreement',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'has_active_agreement' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    public function expirations(): HasMany
    {
        return $this->hasMany(HabilitationExpiration::class, 'document_number', 'document_number');
    }
}
