<?php

namespace App\Models;

use App\Enums\HabilitationDocumentKind;
use App\Enums\HabilitationDocumentStatus;
use App\Enums\HabilitationExtractionStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HabilitationDocument extends Model
{
    /** @use HasFactory<\Database\Factories\HabilitationDocumentFactory> */
    use HasFactory;

    protected $fillable = [
        'kind',
        'document_type',
        'document_number',
        'full_name',
        'email',
        'process',
        'hospital',
        'file_disk',
        'file_path',
        'file_original_name',
        'file_mime',
        'file_size',
        'status',
        'extraction_status',
        'extracted_data',
        'reviewed_data',
        'validation_issues',
        'rejection_reason',
        'reviewed_by',
        'reviewed_at',
        'export_batch_id',
        'exported_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => HabilitationDocumentKind::class,
            'status' => HabilitationDocumentStatus::class,
            'extraction_status' => HabilitationExtractionStatus::class,
            'extracted_data' => 'array',
            'reviewed_data' => 'array',
            'validation_issues' => 'array',
            'file_size' => 'integer',
            'reviewed_at' => 'datetime',
            'exported_at' => 'datetime',
        ];
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function exportBatch(): BelongsTo
    {
        return $this->belongsTo(HabilitationExportBatch::class, 'export_batch_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(HabilitationDocumentLog::class)->latest('id');
    }

    /**
     * Datos vigentes del documento: los revisados por Talento Humano o, en su defecto, los extraídos.
     *
     * @return array<string, mixed>
     */
    public function effectiveData(): array
    {
        return $this->reviewed_data ?? $this->extracted_data ?? [];
    }
}
