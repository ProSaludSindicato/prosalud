<?php

namespace App\Http\Resources\Habilitation;

use App\Models\HabilitationExportBatch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HabilitationExportBatch
 */
class HabilitationExportBatchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'documents_count' => $this->documents_count,
            'file_name' => basename($this->path),
            'user' => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
