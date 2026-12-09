<?php

namespace App\Services\Metrics\AnnualImpact\Sections;

use App\Models\SocioDemographicSurvey;
use App\Models\VaccinationSurvey;

class SurveysSection extends AbstractSection
{
    public function key(): string
    {
        return 'surveys';
    }

    protected function build(array $results): array
    {
        $socio = $this->hasTables('socio_demographic_surveys') ? $this->socioDemographic() : ['total' => 0, 'by_month' => []];
        $vaccination = $this->hasTables('vaccination_surveys') ? $this->vaccination() : ['total' => 0, 'by_month' => []];

        return [
            'available' => true,
            'total' => $socio['total'] + $vaccination['total'],
            'by_month' => $this->sumSeries($socio['by_month'], $vaccination['by_month']),
            'socio_demographic' => $socio,
            'vaccination' => $vaccination,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function socioDemographic(): array
    {
        $base = $this->inPeriod(SocioDemographicSurvey::query(), 'created_at');

        return [
            'total' => (clone $base)->count(),
            'by_month' => $this->monthly(SocioDemographicSurvey::query(), 'created_at'),
            'by_type' => $this->countBy($base, 'survey_type', null, 'active_affiliate'),
            'by_hospital' => $this->countBy($base, 'hospital'),
            'by_profession' => $this->countBy($base, 'profesion', 15),
            'signed' => (clone $base)->whereNotNull('firma_path')->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function vaccination(): array
    {
        $base = $this->inPeriod(VaccinationSurvey::query(), 'created_at');

        return [
            'total' => (clone $base)->count(),
            'by_month' => $this->monthly(VaccinationSurvey::query(), 'created_at'),
            'by_hospital' => $this->countBy($base, 'hospital'),
            'signed' => (clone $base)->whereNotNull('firma_path')->count(),
        ];
    }
}
