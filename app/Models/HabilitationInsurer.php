<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class HabilitationInsurer extends Model
{
    /** @use HasFactory<\Database\Factories\HabilitationInsurerFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'aliases',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * @return list<string>
     */
    public function searchableNames(): array
    {
        return array_values(array_filter([$this->name, ...($this->aliases ?? [])]));
    }
}
