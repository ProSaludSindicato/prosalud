<?php

namespace App\Http\Resources\Habilitation;

use App\Models\HabilitationExpiration;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HabilitationExpiration
 */
class HabilitationExpirationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'document_type' => $this->document_type,
            'document_number' => $this->document_number,
            'full_name' => $this->full_name,
            'email' => $this->email,
            'kind' => $this->kind->value,
            'kind_label' => $this->kind->label(),
            'item_name' => $this->item_name,
            'expires_at' => $this->expires_at->toDateString(),
            'days_left' => (int) today()->diffInDays($this->expires_at, false),
            'has_registered_expiration' => (bool) $this->has_registered_expiration,
            'reminders_sent' => $this->whenCounted('reminderLogs'),
            'synced_at' => $this->synced_at?->toISOString(),
        ];
    }
}
