<?php

namespace App\Contracts;

interface HabilitationExpirationSource
{
    /**
     * Afiliados con su convenio activo (hospital y cargo) y los cursos y póliza registrados.
     *
     * Las fechas van en formato Y-m-d; issued_at y source_status pueden ser null.
     *
     * @return iterable<array{
     *     affiliate: array{document_type: ?string, document_number: string, full_name: ?string, email: ?string, hospital: ?string, process: ?string},
     *     items: list<array{kind: string, item_name: string, issued_at: ?string, expires_at: string, source_status: ?string}>
     * }>
     */
    public function fetch(): iterable;

    /**
     * Un afiliado por número de documento, con la misma forma que cada elemento de fetch(); null si no existe en la fuente.
     *
     * @return array{affiliate: array<string, mixed>, items: list<array<string, mixed>>}|null
     *
     * @throws \Throwable si la fuente no está disponible
     */
    public function fetchAffiliate(string $documentNumber): ?array;
}
