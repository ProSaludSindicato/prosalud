<?php

namespace App\Http\Controllers\Habilitation;

use App\Http\Controllers\Controller;
use App\Http\Requests\Habilitation\ListHabilitationExpirationsRequest;
use App\Http\Resources\Habilitation\HabilitationExpirationResource;
use App\Http\Resources\Habilitation\HabilitationReminderLogResource;
use App\Models\HabilitationExpiration;
use App\Models\HabilitationReminderLog;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class HabilitationMonitoringController extends Controller
{
    public function expirations(ListHabilitationExpirationsRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $window = $validated['window'] ?? '30';

        $expirations = HabilitationExpiration::query()
            ->withCount('reminderLogs')
            ->when($window === 'expired', fn ($query) => $query->where('expires_at', '<', today()))
            ->when(is_numeric($window), fn ($query) => $query->whereBetween('expires_at', [today(), today()->addDays((int) $window)]))
            ->when($validated['kind'] ?? null, fn ($query, $kind) => $query->where('kind', $kind))
            ->when($validated['search'] ?? null, fn ($query, $search) => $query->where(fn ($inner) => $inner
                ->where('document_number', 'like', "%{$search}%")
                ->orWhere('full_name', 'like', "%{$search}%")))
            ->orderBy('expires_at')
            ->paginate(25);

        return HabilitationExpirationResource::collection($expirations)->additional(['success' => true]);
    }

    public function reminderLogs(): AnonymousResourceCollection
    {
        $logs = HabilitationReminderLog::query()->with('expiration')->latest('id')->paginate(25);

        return HabilitationReminderLogResource::collection($logs)->additional(['success' => true]);
    }
}
