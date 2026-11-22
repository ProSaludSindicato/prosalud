<?php

namespace App\Services\Habilitation;

use App\Models\HabilitationAffiliateSnapshot;
use App\Services\AfiliadoService;
use Illuminate\Support\Facades\Log;

class HabilitationAffiliateProfileService
{
    public function __construct(private AfiliadoService $afiliadoService) {}

    /**
     * Datos del afiliado registrados en ProSanet: nombre, correo de contacto, proceso (cargo) y hospital (cliente) del convenio activo.
     *
     * Usa el último snapshot sincronizado desde ProSanet y, si no existe o está incompleto, consulta la API.
     * El correo no lo edita el afiliado aquí: si está desactualizado debe solicitar la actualización de datos personales.
     *
     * @return array{full_name: ?string, email: ?string, process: ?string, hospital: ?string}
     */
    public function resolve(string $documentType, string $documentNumber): array
    {
        $snapshot = HabilitationAffiliateSnapshot::query()->where('document_number', $documentNumber)->first();

        if ($snapshot && filled($snapshot->email) && ($snapshot->process || $snapshot->hospital)) {
            return [
                'full_name' => $snapshot->full_name,
                'email' => $snapshot->email,
                'process' => $snapshot->process,
                'hospital' => $snapshot->hospital,
            ];
        }

        $fallback = [
            'full_name' => $snapshot?->full_name,
            'email' => $snapshot?->email,
            'process' => $snapshot?->process,
            'hospital' => $snapshot?->hospital,
        ];

        try {
            $afiliado = $this->afiliadoService->getAfiliadoBasicWithConvenios($documentType, $documentNumber);
        } catch (\Throwable $exception) {
            Log::warning('No fue posible consultar el afiliado en ProSanet para documentos de habilitación', [
                'error' => $exception->getMessage(),
            ]);

            return $fallback;
        }

        if (! is_array($afiliado)) {
            return $fallback;
        }

        $convenios = collect($afiliado['convenios'] ?? []);
        $convenio = $convenios->firstWhere('estado', 'Activo') ?? $convenios->first();
        $fullName = trim(($afiliado['nombres'] ?? '').' '.($afiliado['apellidos'] ?? ''));
        $email = trim((string) ($afiliado['correo_personal'] ?? ''));

        return [
            'full_name' => $fullName !== '' ? $fullName : $fallback['full_name'],
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : $fallback['email'],
            'process' => filled($convenio['proceso'] ?? null) ? (string) $convenio['proceso'] : $fallback['process'],
            'hospital' => filled($convenio['cliente'] ?? null) && $convenio['cliente'] !== 'SIN ASIGNAR' ? (string) $convenio['cliente'] : $fallback['hospital'],
        ];
    }
}
