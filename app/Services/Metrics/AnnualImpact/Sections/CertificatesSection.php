<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Constants\RequestTypes;
use App\Models\CertificadoConvenioRecord;
use App\Models\RequestForm;

class CertificatesSection extends AbstractSection
{
    public function key(): string
    {
        return 'certificates';
    }

    protected function build(array $results): array
    {
        if (! $this->hasTables('certificado_convenio_records')) {
            return ['available' => false];
        }

        $base = $this->inPeriod(CertificadoConvenioRecord::query(), 'generated_at');
        $total = (clone $base)->count();

        $manualRequests = $this->hasTables('request_forms')
            ? $this->inPeriod(RequestForm::query(), 'created_at')
                ->where('request_type', RequestTypes::CERTIFICADO_CONVENIO)
                ->count()
            : 0;

        return [
            'available' => true,
            'total' => $total,
            'by_month' => $this->monthly(CertificadoConvenioRecord::query(), 'generated_at'),
            'by_type' => $this->countBy($base, 'tipo_certificado', null, 'fecha_ingreso_retiro'),
            'with_compensations' => (clone $base)->where('tiene_compensaciones', true)->count(),
            'directed_to_entity' => (clone $base)->where('dirigido_a_entidad', true)->count(),
            'unique_affiliates' => (clone $base)->distinct()->count('document_number'),
            'certificate_requests_handled_by_staff' => $manualRequests,
            'automatic_share' => $this->percentage($total, $total + $manualRequests),
            'note' => 'Cada registro es un certificado generado por el sistema (Word → PDF) sin redacción manual. '
                .'certificate_requests_handled_by_staff son solicitudes de certificado que pasaron por la bandeja de solicitudes.',
        ];
    }
}
