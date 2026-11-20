<?php

namespace App\Services\Habilitation;

use App\Models\HabilitationAffiliateSnapshot;
use App\Services\AfiliadoService;
use Illuminate\Support\Facades\Log;

class HabilitationAffiliateProfileService
{
    public function __construct(private AfiliadoService $afiliadoService) {}

    /**
     * Proceso (cargo) y hospital (cliente) del convenio activo del afiliado.
     *
     * Usa el último snapshot sincronizado desde ProSanet y, si no existe, consulta la API.
     *
     * @return array{process: ?string, hospital: ?string}
     */
    public function resolve(string $documentType, string $documentNumber): array
    {
        $snapshot = HabilitationAffiliateSnapshot::query()->where('document_number', $documentNumber)->first();

        if ($snapshot && ($snapshot->process || $snapshot->hospital)) {
            return ['process' => $snapshot->process, 'hospital' => $snapshot->hospital];
        }

        try {
            $afiliado = $this->afiliadoService->getAfiliadoBasicWithConvenios($documentType, $documentNumber);
        } catch (\Throwable $exception) {
            Log::warning('No fue posible consultar el convenio del afiliado para documentos de habilitación', [
                'error' => $exception->getMessage(),
            ]);

            return ['process' => null, 'hospital' => null];
        }

        if (! is_array($afiliado)) {
            return ['process' => null, 'hospital' => null];
        }

        $convenios = collect($afiliado['convenios'] ?? []);
        $convenio = $convenios->firstWhere('estado', 'Activo') ?? $convenios->first();

        return [
            'process' => filled($convenio['proceso'] ?? null) ? (string) $convenio['proceso'] : null,
            'hospital' => filled($convenio['cliente'] ?? null) && $convenio['cliente'] !== 'SIN ASIGNAR' ? (string) $convenio['cliente'] : null,
        ];
    }
}
