<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class HabilitationRequirementProfile extends Model
{
    /** @use HasFactory<\Database\Factories\HabilitationRequirementProfileFactory> */
    use HasFactory;

    protected $fillable = [
        'habilitation_hospital_id',
        'name',
        'process_aliases',
    ];

    protected function casts(): array
    {
        return [
            'process_aliases' => 'array',
        ];
    }

    public function hospital(): BelongsTo
    {
        return $this->belongsTo(HabilitationHospital::class, 'habilitation_hospital_id');
    }

    public function courseTypes(): BelongsToMany
    {
        return $this->belongsToMany(HabilitationCourseType::class, 'habilitation_profile_course_type');
    }
}
