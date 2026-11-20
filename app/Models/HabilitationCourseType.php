<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class HabilitationCourseType extends Model
{
    /** @use HasFactory<\Database\Factories\HabilitationCourseTypeFactory> */
    use HasFactory;

    protected $fillable = [
        'prosanet_id',
        'name',
        'code',
        'aliases',
        'has_expiration',
        'validity_months',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'prosanet_id' => 'integer',
            'aliases' => 'array',
            'has_expiration' => 'boolean',
            'validity_months' => 'integer',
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
     * Etiqueta del curso tal como la espera la importación de ProSanet ("id:NOMBRE").
     */
    public function prosanetLabel(): string
    {
        return $this->prosanet_id ? "{$this->prosanet_id}:{$this->name}" : $this->name;
    }

    public function requirementProfiles(): BelongsToMany
    {
        return $this->belongsToMany(HabilitationRequirementProfile::class, 'habilitation_profile_course_type');
    }

    /**
     * @return list<string>
     */
    public function searchableNames(): array
    {
        return array_values(array_filter([$this->name, $this->code, ...($this->aliases ?? [])]));
    }
}
