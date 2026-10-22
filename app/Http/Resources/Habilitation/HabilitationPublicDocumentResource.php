<?php

namespace App\Http\Resources\Habilitation;

use App\Models\HabilitationDocument;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Vista reducida del documento para el afiliado (sin datos internos de revisión).
 *
 * @mixin HabilitationDocument
 */
class HabilitationPublicDocumentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isFinal = in_array($this->status->value, ['approved', 'rejected'], true);

        return [
            'id' => $this->id,
            'reference' => 'HAB-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT),
            'kind' => $this->kind->value,
            'kind_label' => $this->kind->label(),
            'file_name' => $this->file_original_name,
            'status' => $isFinal ? $this->status->value : 'in_review',
            'status_label' => $isFinal ? $this->status->label() : 'En revisión',
            'rejection_reason' => $this->rejection_reason,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
