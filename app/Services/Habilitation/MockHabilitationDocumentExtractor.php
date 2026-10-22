<?php

namespace App\Services\Habilitation;

use App\Contracts\HabilitationDocumentExtractor;
use App\Enums\HabilitationDocumentKind;
use App\Exceptions\HabilitationExtractionException;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationDocument;
use App\Models\HabilitationInsurer;
use App\Models\HabilitationMinInsuredAmount;
use Illuminate\Support\Str;

/**
 * Extractor simulado mientras no se cuente con documentos reales de ProSalud.
 *
 * Devuelve datos plausibles a partir del afiliado y de los catálogos. Si el nombre
 * del archivo contiene "fallo" simula un error de extracción y si contiene
 * "inconsistente" devuelve datos que no superan las validaciones.
 */
class MockHabilitationDocumentExtractor implements HabilitationDocumentExtractor
{
    public function extract(HabilitationDocument $document): array
    {
        $fileName = Str::lower($document->file_original_name);

        if (Str::contains($fileName, 'fallo')) {
            throw new HabilitationExtractionException('Extracción simulada fallida.');
        }

        $inconsistent = Str::contains($fileName, 'inconsistente');
        $issuedAt = now()->subMonths(2)->startOfDay();

        if ($document->kind === HabilitationDocumentKind::Course) {
            $courseType = HabilitationCourseType::query()->active()->orderBy('id')->first();

            return [
                'course_name' => $inconsistent ? 'Curso no registrado' : ($courseType?->name ?? 'Código Fucsia'),
                'holder_name' => $document->full_name,
                'holder_document' => $inconsistent ? '000000' : $document->document_number,
                'issuer' => 'Entidad certificadora de ejemplo',
                'issued_at' => $issuedAt->toDateString(),
                'expires_at' => $courseType && ! $courseType->has_expiration
                    ? null
                    : $issuedAt->copy()->addMonths($courseType->validity_months ?? 24)->toDateString(),
            ];
        }

        $insurer = HabilitationInsurer::query()->active()->orderBy('id')->first();
        $minAmount = HabilitationMinInsuredAmount::query()
            ->where('process', $document->process)
            ->value('min_amount');

        return [
            'policy_number' => 'POL-'.str_pad((string) $document->id, 8, '0', STR_PAD_LEFT),
            'insurer' => $insurer?->name ?? 'Seguros del Estado',
            'insured_name' => $document->full_name,
            'insured_document' => $document->document_number,
            'insured_amount' => $inconsistent ? 100_000_000 : (int) ($minAmount ?? 700_000_000),
            'issued_at' => $issuedAt->toDateString(),
            'expires_at' => $inconsistent
                ? now()->subDay()->toDateString()
                : $issuedAt->copy()->addYear()->toDateString(),
        ];
    }
}
