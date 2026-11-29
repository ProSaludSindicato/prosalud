<?php

namespace App\Services\Habilitation;

use App\Contracts\HabilitationExpirationSource;
use App\Enums\HabilitationDocumentKind;
use App\Models\HabilitationAffiliateSnapshot;
use App\Models\HabilitationExpiration;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * Copia local de lo que ProSanet tiene de cada afiliado: hospital y cargo del convenio activo, cursos y póliza.
 *
 * Es la base para no dar por faltante un curso que el afiliado ya tiene vigente en ProSanet.
 */
class HabilitationAffiliateSyncService
{
    public const STATUS_SYNCED = 'synced';

    public const STATUS_NOT_FOUND = 'not_found';

    public const STATUS_UNAVAILABLE = 'unavailable';

    public const STATUS_INACTIVE = 'inactive';

    public function __construct(
        private HabilitationExpirationSource $source,
        private HabilitationCatalogService $catalog,
    ) {}

    /**
     * Consulta ProSanet para el afiliado si no hay datos o tienen más de las horas configuradas.
     *
     * @return array{status: string, synced_at: ?string}
     */
    public function ensureFresh(string $documentNumber): array
    {
        $snapshot = HabilitationAffiliateSnapshot::query()->where('document_number', $documentNumber)->first();
        $maxAgeHours = (int) config('habilitation.affiliate_sync_max_age_hours', 12);

        if ($snapshot?->synced_at && $snapshot->synced_at->gt(now()->subHours($maxAgeHours))) {
            return ['status' => self::STATUS_SYNCED, 'synced_at' => $snapshot->synced_at->toIso8601String()];
        }

        return $this->syncAffiliate($documentNumber);
    }

    /**
     * Al buscar por número de documento en el panel, trae de ProSanet al afiliado si aún no está en la copia local.
     *
     * Devuelve null cuando la búsqueda no es un documento o el afiliado ya estaba sincronizado y activo,
     * e "inactive" cuando el afiliado no tiene convenio activo.
     *
     * @return array{status: string, synced_at: ?string}|null
     */
    public function lookupMissing(?string $search): ?array
    {
        $documentNumber = trim((string) $search);

        if (! preg_match('/^\d{5,15}$/', $documentNumber)) {
            return null;
        }

        $snapshot = HabilitationAffiliateSnapshot::query()->where('document_number', $documentNumber)->first();
        $result = $snapshot ? null : $this->syncAffiliate($documentNumber);
        $snapshot ??= HabilitationAffiliateSnapshot::query()->where('document_number', $documentNumber)->first();

        // Se avisa por qué no aparece un afiliado retirado o inactivo: no se incluye en cumplimiento ni en vencimientos.
        if ($snapshot && ! $snapshot->has_active_agreement) {
            return ['status' => self::STATUS_INACTIVE, 'synced_at' => $snapshot->synced_at?->toIso8601String()];
        }

        return $result;
    }

    /**
     * @return array{status: string, synced_at: ?string}
     */
    public function syncAffiliate(string $documentNumber): array
    {
        $startedAt = now();

        try {
            $record = $this->source->fetchAffiliate($documentNumber);
        } catch (\Throwable $exception) {
            Log::warning('No fue posible consultar en ProSanet los cursos del afiliado', ['error' => $exception->getMessage()]);

            $snapshot = HabilitationAffiliateSnapshot::query()->where('document_number', $documentNumber)->first();

            return ['status' => self::STATUS_UNAVAILABLE, 'synced_at' => $snapshot?->synced_at?->toIso8601String()];
        }

        if ($record === null) {
            return ['status' => self::STATUS_NOT_FOUND, 'synced_at' => null];
        }

        $this->store($record, $startedAt);
        HabilitationExpiration::query()
            ->where('document_number', $documentNumber)
            ->where('synced_at', '<', $startedAt)
            ->delete();

        return ['status' => self::STATUS_SYNCED, 'synced_at' => $startedAt->toIso8601String()];
    }

    /**
     * Guarda un afiliado de la fuente con sus cursos y póliza; devuelve cuántos vencimientos se guardaron.
     *
     * @param  array{affiliate: array<string, mixed>, items: list<array<string, mixed>>}  $record
     */
    public function store(array $record, CarbonInterface $syncedAt): int
    {
        $affiliate = $record['affiliate'];

        HabilitationAffiliateSnapshot::query()->updateOrCreate(
            ['document_number' => $affiliate['document_number']],
            [
                'document_type' => $affiliate['document_type'],
                'full_name' => $affiliate['full_name'],
                'email' => $affiliate['email'],
                'hospital' => $affiliate['hospital'],
                'process' => $affiliate['process'],
                'has_active_agreement' => $affiliate['has_active_agreement'] ?? filled($affiliate['hospital'] ?? null),
                'synced_at' => $syncedAt,
            ],
        );

        foreach ($record['items'] as $item) {
            $courseType = $item['kind'] === HabilitationDocumentKind::Course->value ? $this->catalog->matchCourseType($item['item_name']) : null;

            HabilitationExpiration::query()->updateOrCreate(
                [
                    'document_number' => $affiliate['document_number'],
                    'kind' => $item['kind'],
                    'item_name' => $item['item_name'],
                ],
                [
                    'document_type' => $affiliate['document_type'],
                    'full_name' => $affiliate['full_name'],
                    'email' => $affiliate['email'],
                    'habilitation_course_type_id' => $courseType?->id,
                    'issued_at' => $item['issued_at'],
                    'expires_at' => $item['expires_at'],
                    // ProSanet registra los cursos sin vencimiento con la misma fecha de expedición y vencimiento.
                    'has_registered_expiration' => $item['issued_at'] === null || $item['issued_at'] !== $item['expires_at'],
                    'source_status' => $item['source_status'],
                    'synced_at' => $syncedAt,
                ],
            );
        }

        return count($record['items']);
    }
}
