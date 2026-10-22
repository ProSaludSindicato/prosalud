<?php

namespace App\Services\Habilitation;

use App\Services\AfiliadoService;
use Illuminate\Support\Facades\Log;

class HabilitationAffiliateProfileService
{
    public function __construct(private AfiliadoService $afiliadoService) {}

    /**
     * Proceso (cargo) del afiliado según su convenio activo en ProSanet; null si no se puede determinar.
     */
    public function resolveProcess(string $documentType, string $documentNumber): ?string
    {
        try {
            $afiliado = $this->afiliadoService->getAfiliadoBasicWithConvenios($documentType, $documentNumber);
        } catch (\Throwable $exception) {
            Log::warning('No fue posible consultar el proceso del afiliado para documentos de habilitación', [
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if (! is_array($afiliado)) {
            return null;
        }

        $convenios = collect($afiliado['convenios'] ?? []);
        $convenio = $convenios->firstWhere('estado', 'Activo') ?? $convenios->first();

        return filled($convenio['proceso'] ?? null) ? (string) $convenio['proceso'] : null;
    }
}
