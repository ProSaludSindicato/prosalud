<?php

namespace App\Contracts;

interface HabilitationExpirationSource
{
    /**
     * Vencimientos de cursos y pólizas registrados para los afiliados.
     *
     * @return iterable<array{document_type: ?string, document_number: string, full_name: ?string, email: ?string, kind: string, item_name: string, expires_at: string}>
     */
    public function fetch(): iterable;
}
