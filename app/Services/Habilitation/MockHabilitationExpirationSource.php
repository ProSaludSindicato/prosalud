<?php

namespace App\Services\Habilitation;

use App\Contracts\HabilitationExpirationSource;
use Illuminate\Support\Facades\File;

/**
 * Fuente simulada de vencimientos mientras no se tenga el endpoint de cursos de ProSanet.
 *
 * Lee un archivo JSON donde cada registro indica "expires_in_days" relativo a hoy,
 * para que los recordatorios siempre tengan casos de prueba vigentes.
 */
class MockHabilitationExpirationSource implements HabilitationExpirationSource
{
    public function __construct(private ?string $path = null) {}

    public function fetch(): iterable
    {
        $path = $this->path ?? config('habilitation.mock_expirations_path');

        if (! File::exists($path)) {
            return [];
        }

        $records = json_decode(File::get($path), true) ?? [];

        foreach ($records as $record) {
            yield [
                'document_type' => $record['document_type'] ?? 'CC',
                'document_number' => (string) $record['document_number'],
                'full_name' => $record['full_name'] ?? null,
                'email' => $record['email'] ?? null,
                'kind' => $record['kind'],
                'item_name' => $record['item_name'],
                'expires_at' => now()->addDays((int) $record['expires_in_days'])->toDateString(),
            ];
        }
    }
}
