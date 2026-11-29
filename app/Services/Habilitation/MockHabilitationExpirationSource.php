<?php

namespace App\Services\Habilitation;

use App\Contracts\HabilitationExpirationSource;
use Illuminate\Support\Facades\File;

/**
 * Fuente simulada de vencimientos para pruebas locales sin ProSanet.
 *
 * Lee un archivo JSON con afiliados; las fechas se indican en días relativos a hoy
 * ("issued_in_days", "expires_in_days") para que siempre haya casos vigentes.
 */
class MockHabilitationExpirationSource implements HabilitationExpirationSource
{
    public function __construct(private ?string $path = null) {}

    public function fetchAffiliate(string $documentNumber): ?array
    {
        foreach ($this->fetch() as $record) {
            if ($record['affiliate']['document_number'] === $documentNumber) {
                return $record;
            }
        }

        return null;
    }

    public function fetch(): iterable
    {
        $path = $this->path ?? config('habilitation.mock_expirations_path');

        if (! File::exists($path)) {
            return [];
        }

        foreach (json_decode(File::get($path), true) ?? [] as $record) {
            yield [
                'affiliate' => [
                    'document_type' => $record['document_type'] ?? 'CC',
                    'document_number' => (string) $record['document_number'],
                    'full_name' => $record['full_name'] ?? null,
                    'email' => $record['email'] ?? null,
                    'hospital' => $record['hospital'] ?? null,
                    'process' => $record['process'] ?? null,
                    'has_active_agreement' => $record['has_active_agreement'] ?? filled($record['hospital'] ?? null),
                ],
                'items' => array_map(fn (array $item) => [
                    'kind' => $item['kind'],
                    'item_name' => $item['item_name'],
                    'issued_at' => isset($item['issued_in_days']) ? now()->addDays((int) $item['issued_in_days'])->toDateString() : null,
                    'expires_at' => now()->addDays((int) $item['expires_in_days'])->toDateString(),
                    'source_status' => $item['status'] ?? null,
                ], $record['items'] ?? []),
            ];
        }
    }
}
