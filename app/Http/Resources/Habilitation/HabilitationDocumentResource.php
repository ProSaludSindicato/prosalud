<?php

namespace App\Http\Resources\Habilitation;

use App\Models\HabilitationDocument;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HabilitationDocument
 */
class HabilitationDocumentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => 'HAB-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT),
            'kind' => $this->kind->value,
            'kind_label' => $this->kind->label(),
            'document_type' => $this->document_type,
            'document_number' => $this->document_number,
            'full_name' => $this->full_name,
            'email' => $this->email,
            'process' => $this->process,
            'file' => [
                'name' => $this->file_original_name,
                'mime' => $this->file_mime,
                'size' => $this->file_size,
            ],
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'extraction_status' => $this->extraction_status->value,
            'extracted_data' => $this->extracted_data,
            'reviewed_data' => $this->reviewed_data,
            'data' => $this->effectiveData(),
            'validation_issues' => $this->validation_issues ?? [],
            'rejection_reason' => $this->rejection_reason,
            'reviewer' => $this->whenLoaded('reviewer', fn () => $this->reviewer ? ['id' => $this->reviewer->id, 'name' => $this->reviewer->name] : null),
            'reviewed_at' => $this->reviewed_at?->toISOString(),
            'exported_at' => $this->exported_at?->toISOString(),
            'export_batch_id' => $this->export_batch_id,
            'logs' => HabilitationDocumentLogResource::collection($this->whenLoaded('logs')),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
