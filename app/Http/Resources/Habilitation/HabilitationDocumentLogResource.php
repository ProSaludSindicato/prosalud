<?php

namespace App\Http\Resources\Habilitation;

use App\Models\HabilitationDocumentLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HabilitationDocumentLog
 */
class HabilitationDocumentLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action,
            'from_status' => $this->from_status,
            'to_status' => $this->to_status,
            'user' => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null,
            'notes' => $this->notes,
            'meta' => $this->meta,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
