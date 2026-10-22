<?php

namespace App\Http\Resources\Habilitation;

use App\Models\HabilitationReminderLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HabilitationReminderLog
 */
class HabilitationReminderLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'stage' => $this->stage,
            'recipient' => $this->recipient,
            'status' => $this->status,
            'error' => $this->error,
            'expires_at' => $this->expires_at?->toDateString(),
            'sent_at' => $this->sent_at?->toISOString(),
            'expiration' => $this->whenLoaded('expiration', fn () => $this->expiration ? [
                'document_number' => $this->expiration->document_number,
                'full_name' => $this->expiration->full_name,
                'kind_label' => $this->expiration->kind->label(),
                'item_name' => $this->expiration->item_name,
            ] : null),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
