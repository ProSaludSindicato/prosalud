<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HabilitationHospital extends Model
{
    /** @use HasFactory<\Database\Factories\HabilitationHospitalFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'aliases',
    ];

    protected function casts(): array
    {
        return [
            'aliases' => 'array',
        ];
    }

    public function profiles(): HasMany
    {
        return $this->hasMany(HabilitationRequirementProfile::class);
    }

    /**
     * @return list<string>
     */
    public function searchableNames(): array
    {
        return array_values(array_filter([$this->name, ...($this->aliases ?? [])]));
    }
}
