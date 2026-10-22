<?php

namespace App\Services\Habilitation;

use App\Contracts\HabilitationExpirationSource;
use App\Enums\HabilitationDocumentKind;
use App\Services\ProSanetAfiliadoMapper;
use App\Services\ProSanetApiService;

/**
 * Vencimientos desde la API de ProSanet.
 *
 * Pólizas: usa los campos ya expuestos por employees-api/detail (policy_expiration_date, policy_issuer).
 * Cursos: TODO pendiente de que ProSalud comparta el endpoint y la estructura; por ahora se lee
 * una lista "courses" con name/expiration_date si llega en el detalle.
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
                if (is_array($item)) {
                    yield from $this->mapItem($item);
                }
            }

            $pageCount = max(1, (int) ($response['pagination']['pageCount'] ?? 1));
            $page++;
        } while ($page <= $pageCount);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return iterable<array<string, mixed>>
     */
    private function mapItem(array $item): iterable
    {
        $afiliado = $this->mapper->mapDetailItemToAfiliadoFull($item);

        if (blank($afiliado['documento'] ?? null)) {
            return;
        }

        $base = [
            'document_type' => $afiliado['tipo_documento'] ?? null,
            'document_number' => (string) $afiliado['documento'],
            'full_name' => trim(($afiliado['nombres'] ?? '').' '.($afiliado['apellidos'] ?? '')) ?: null,
            'email' => $afiliado['correo_personal'] ?? null,
        ];

        if (filled($afiliado['fecha_vencimiento_poliza'] ?? null)) {
            yield $base + [
                'kind' => HabilitationDocumentKind::Policy->value,
                'item_name' => $afiliado['emisor_poliza'] ?: 'Póliza de responsabilidad civil',
                'expires_at' => $afiliado['fecha_vencimiento_poliza'],
            ];
        }

        foreach ($item['courses'] ?? [] as $course) {
            if (is_array($course) && filled($course['expiration_date'] ?? null) && filled($course['name'] ?? null)) {
                yield $base + [
                    'kind' => HabilitationDocumentKind::Course->value,
                    'item_name' => (string) $course['name'],
                    'expires_at' => (string) $course['expiration_date'],
                ];
            }
        }
    }
}
