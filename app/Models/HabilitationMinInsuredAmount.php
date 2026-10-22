<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class HabilitationMinInsuredAmount extends Model
{
    /** @use HasFactory<\Database\Factories\HabilitationMinInsuredAmountFactory> */
    use HasFactory;

    protected $fillable = [
        'process',
        'min_amount',
    ];

    protected function casts(): array
    {
        return [
            'min_amount' => 'integer',
        ];
    }
}
