<?php

namespace App\Services\Habilitation;

use App\Contracts\HabilitationExpirationSource;
use App\Enums\HabilitationDocumentKind;
use App\Services\ProSanetAfiliadoMapper;
use App\Services\ProSanetApiService;

/**
 * Afiliados, cursos y póliza desde la API de ProSanet (employees-api/detail).
 *
 * Cursos: lista "courses" con name, expedition_date, expiration_date y status.
 * Póliza: campos policy_expiration_date y policy_issuer de la información laboral.
 */
class ProSanetHabilitationExpirationSource implements HabilitationExpirationSource
{
    private const PER_PAGE = 100;

    public function __construct(
        private ProSanetApiService $proSanetApiService,
        private ProSanetAfiliadoMapper $mapper,
    ) {}

    public function fetch(): iterable
    {
        $page = 1;

        do {
            $response = $this->proSanetApiService->getDetail(['page' => $page, 'per-page' => self::PER_PAGE]);

            foreach ($response['items'] ?? [] as $item) {
                if (is_array($item) && ($record = $this->mapItem($item)) !== null) {
                    yield $record;
                }
            }

            $pageCount = max(1, (int) ($response['pagination']['pageCount'] ?? 1));
            $page++;
        } while ($page <= $pageCount);
    }

    public function fetchAffiliate(string $documentNumber): ?array
    {
        $response = $this->proSanetApiService->getDetail(['document_number' => $documentNumber, 'page' => 1, 'per-page' => 20]);

        foreach ($response['items'] ?? [] as $item) {
            $record = is_array($item) ? $this->mapItem($item) : null;

            if ($record !== null && $record['affiliate']['document_number'] === $documentNumber) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function mapItem(array $item): ?array
    {
        $afiliado = $this->mapper->mapDetailItemToAfiliadoFull($item);

        if (blank($afiliado['documento'] ?? null)) {
            return null;
        }

        $convenios = collect($this->mapper->mapDetailItemToConveniosFull($item, $afiliado['documento']));
        $convenio = $convenios->firstWhere('estado', 'Activo');
        $items = [];

        if (filled($afiliado['fecha_vencimiento_poliza'] ?? null)) {
            $items[] = [
                'kind' => HabilitationDocumentKind::Policy->value,
                'item_name' => $afiliado['emisor_poliza'] ?: 'Póliza de responsabilidad civil',
                'issued_at' => null,
                'expires_at' => $afiliado['fecha_vencimiento_poliza'],
                'source_status' => null,
            ];
        }

        foreach ($item['courses'] ?? [] as $course) {
            if (is_array($course) && filled($course['name'] ?? null) && filled($course['expiration_date'] ?? null)) {
                $items[] = [
                    'kind' => HabilitationDocumentKind::Course->value,
                    'item_name' => trim((string) $course['name']),
                    'issued_at' => $course['expedition_date'] ?? null,
                    'expires_at' => (string) $course['expiration_date'],
                    'source_status' => $course['status'] ?? null,
                ];
            }
        }

        return [
            'affiliate' => [
                'document_type' => $afiliado['tipo_documento'] ?? null,
                'document_number' => (string) $afiliado['documento'],
                'full_name' => trim(($afiliado['nombres'] ?? '').' '.($afiliado['apellidos'] ?? '')) ?: null,
                'email' => $afiliado['correo_personal'] ?? null,
                'hospital' => $convenio['cliente'] ?? null,
                'process' => $convenio['proceso'] ?? null,
                'has_active_agreement' => $convenio !== null,
            ],
            'items' => $items,
        ];
    }
}
