<?php

namespace App\Services\Habilitation;

use App\Enums\HabilitationDocumentKind;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationDocument;
use Carbon\Carbon;

class HabilitationValidationService
{
    public function __construct(private HabilitationCatalogService $catalog) {}

    /**
     * Valida los datos de un documento frente a los parámetros de ProSalud.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{code: string, message: string}>
     */
    public function validate(HabilitationDocument $document, array $data): array
    {
        $isCourse = $document->kind === HabilitationDocumentKind::Course;
        $issues = [];

        $holderDocument = $data[$isCourse ? 'holder_document' : 'insured_document'] ?? null;
        $holderName = $data[$isCourse ? 'holder_name' : 'insured_name'] ?? null;

        if (blank($holderDocument)) {
            $issues[] = $this->issue('missing_document', 'El documento no muestra el número de identificación del titular; verifica el nombre antes de aprobar.');
        } elseif ($this->digits($holderDocument) !== $this->digits($document->document_number)) {
            $issues[] = $this->issue('document_mismatch', 'El número de documento no corresponde al afiliado.');
        }

        if (filled($holderName) && filled($document->full_name) && $this->nameSimilarity($holderName, $document->full_name) < config('habilitation.name_similarity_threshold')) {
            $issues[] = $this->issue('name_mismatch', 'El nombre del titular no coincide con el del afiliado.');
        }

        if (blank($data['issued_at'] ?? null)) {
            $issues[] = $this->issue('missing_issue_date', 'No se identificó la fecha de expedición.');
        }

        $issues = [...$issues, ...($isCourse ? $this->courseIssues($data) : $this->policyIssues($document, $data))];

        $expiresAt = $this->date($data['expires_at'] ?? null);
        if ($expiresAt && $expiresAt->lt(today())) {
            $issues[] = $this->issue('expired', 'El documento se encuentra vencido.');
        }

        return $issues;
    }

    /**
     * Ajusta el curso sugerido por la IA contrastándolo con el nombre del certificado y el perfil del afiliado.
     *
     * Solo se aplica a lo extraído automáticamente; el curso elegido por un revisor no se modifica.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolveExtractedCourse(HabilitationDocument $document, array $data): array
    {
        if ($document->kind !== HabilitationDocumentKind::Course) {
            return $data;
        }

        $suggested = isset($data['course_prosanet_id']) ? (int) $data['course_prosanet_id'] : null;
        $course = $this->catalog->resolveCourse(
            $suggested,
            $data['course_name'] ?? null,
            $this->catalog->resolveProfile($document->hospital, $document->process),
        );

        $data['course_prosanet_id'] = $course?->prosanet_id;

        if ($course && $course->prosanet_id !== $suggested) {
            $data['course_prosanet_id_suggested'] = $suggested;
        }

        return $data;
    }

    /**
     * Completa datos derivables: código del curso, vencimiento calculado por vigencia y nombre canónico de la aseguradora.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function enrich(HabilitationDocument $document, array $data): array
    {
        if ($document->kind === HabilitationDocumentKind::Course) {
            $courseType = $this->resolveCourseType($data);
            $data['course_prosanet_id'] = $courseType?->prosanet_id;
            $data['course_name_catalog'] = $courseType?->name;
            $data['course_type_code'] = $courseType?->code;

            $issuedAt = $this->date($data['issued_at'] ?? null);
            if ($courseType?->has_expiration && blank($data['expires_at'] ?? null) && $courseType->validity_months && $issuedAt) {
                $data['expires_at'] = $issuedAt->addMonths($courseType->validity_months)->toDateString();
                $data['expires_at_calculated'] = true;
            }

            return $data;
        }

        $data['expires_at'] = $data['valid_until'] ?? $data['expires_at'] ?? null;
        $data['issued_at'] = $data['issued_at'] ?? $data['valid_from'] ?? null;

        $insurer = $this->catalog->matchInsurer($data['insurer'] ?? null);
        $data['insurer_canonical'] = $insurer?->name;
        $data['min_insured_amount'] = $this->catalog->minInsuredAmountFor($document->process);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{code: string, message: string}>
     */
    private function courseIssues(array $data): array
    {
        $courseType = $this->resolveCourseType($data);

        $issues = filled($data['other_certificates'] ?? null)
            ? [$this->issue('multiple_certificates', "El archivo contiene más de un certificado ({$data['other_certificates']}); se tomó el primero. Verifica cuál corresponde o pide cargarlos por separado.")]
            : [];

        if (! $courseType) {
            return [...$issues, $this->issue('unknown_course', 'El curso no está en el catálogo de cursos de habilitación.')];
        }

        if ($courseType->has_expiration && blank($data['expires_at'] ?? null)) {
            $issues[] = $this->issue('missing_expiration', 'No se identificó la fecha de vencimiento del curso.');
        }

        return $issues;
    }

    /**
     * Curso del catálogo oficial: por el id de ProSanet elegido en la extracción o, en su defecto, por nombre y alias.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveCourseType(array $data): ?HabilitationCourseType
    {
        return $this->catalog->courseTypeByProsanetId(isset($data['course_prosanet_id']) ? (int) $data['course_prosanet_id'] : null)
            ?? $this->catalog->matchCourseType($data['course_name'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{code: string, message: string}>
     */
    private function policyIssues(HabilitationDocument $document, array $data): array
    {
        $issues = [];

        if (! $this->catalog->matchInsurer($data['insurer'] ?? null)) {
            $issues[] = $this->issue('unknown_insurer', 'La aseguradora no está en el listado de aseguradoras aceptadas.');
        }

        if (blank($data['expires_at'] ?? null)) {
            $issues[] = $this->issue('missing_expiration', 'No se identificó la fecha de vencimiento de la póliza.');
        }

        $amount = $data['insured_amount'] ?? null;
        $minAmount = $this->catalog->minInsuredAmountFor($document->process);

        if (blank($amount)) {
            $issues[] = $this->issue('missing_amount', 'No se identificó el monto asegurado.');
        } elseif (blank($document->process)) {
            $issues[] = $this->issue('process_unknown', 'No se identificó el proceso del afiliado para validar el monto asegurado.');
        } elseif ($minAmount === null) {
            $issues[] = $this->issue('process_without_min_amount', "No hay monto mínimo configurado para el proceso {$document->process}.");
        } elseif ((int) $amount < $minAmount) {
            $issues[] = $this->issue('insufficient_amount', 'El monto asegurado ($'.number_format((int) $amount, 0, ',', '.').') es inferior al mínimo del proceso ($'.number_format($minAmount, 0, ',', '.').').');
        }

        return $issues;
    }

    private function nameSimilarity(string $first, string $second): float
    {
        $firstTokens = explode(' ', HabilitationCatalogService::normalize($first));
        $secondTokens = explode(' ', HabilitationCatalogService::normalize($second));
        sort($firstTokens);
        sort($secondTokens);

        similar_text(implode(' ', $firstTokens), implode(' ', $secondTokens), $percent);

        return $percent;
    }

    private function digits(mixed $value): string
    {
        return preg_replace('/\D/', '', (string) $value) ?? '';
    }

    private function date(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{code: string, message: string}
     */
    private function issue(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }
}
