<?php

namespace App\Contracts;

use App\Exceptions\HabilitationExtractionException;
use App\Models\HabilitationDocument;

interface HabilitationDocumentExtractor
{
    /**
     * Extrae los datos estructurados de un documento de habilitación.
     *
     * Cursos: course_name, holder_name, holder_document, issuer, issued_at, expires_at.
     * Pólizas: policy_number, insurer, insured_name, insured_document, insured_amount, issued_at, expires_at.
     * Fechas en formato Y-m-d o null; insured_amount como entero o null.
     *
     * @return array<string, mixed>
     *
     * @throws HabilitationExtractionException
     */
    public function extract(HabilitationDocument $document): array;
}
