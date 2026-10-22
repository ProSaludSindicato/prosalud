<?php

namespace Database\Seeders;

use App\Models\HabilitationCourseType;
use App\Models\HabilitationInsurer;
use App\Models\HabilitationMinInsuredAmount;
use Illuminate\Database\Seeder;

/**
 * Catálogos PROVISIONALES de documentos de habilitación.
 *
 * Deben reemplazarse por los listados oficiales de ProSalud (cursos y vigencias,
 * aseguradoras aceptadas y monto mínimo asegurado por proceso).
 */
class HabilitationCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $courseTypes = [
            ['code' => 'CODIGO_FUCSIA', 'name' => 'Código Fucsia', 'aliases' => ['Atención integral a víctimas de violencia sexual'], 'has_expiration' => true, 'validity_months' => 36],
            ['code' => 'SVB', 'name' => 'Soporte Vital Básico', 'aliases' => ['RCP', 'Reanimación cardiopulmonar', 'BLS'], 'has_expiration' => true, 'validity_months' => 24],
            ['code' => 'SVA', 'name' => 'Soporte Vital Avanzado', 'aliases' => ['ACLS', 'Reanimación avanzada'], 'has_expiration' => true, 'validity_months' => 24],
            ['code' => 'IAAS', 'name' => 'Prevención de infecciones asociadas a la atención en salud', 'aliases' => ['IAAS', 'Control de infecciones'], 'has_expiration' => true, 'validity_months' => 24],
            ['code' => 'RESIDUOS', 'name' => 'Manejo de residuos hospitalarios', 'aliases' => ['Gestión integral de residuos'], 'has_expiration' => false, 'validity_months' => null],
        ];

        foreach ($courseTypes as $courseType) {
            HabilitationCourseType::query()->updateOrCreate(['code' => $courseType['code']], $courseType + ['is_active' => true]);
        }

        $insurers = [
            ['name' => 'Seguros del Estado', 'aliases' => ['Seguros del Estado S.A.']],
            ['name' => 'Mapfre', 'aliases' => ['Mapfre Seguros Generales de Colombia']],
            ['name' => 'Seguros Bolívar', 'aliases' => ['Compañía de Seguros Bolívar']],
            ['name' => 'SURA', 'aliases' => ['Seguros Generales Suramericana', 'Suramericana']],
            ['name' => 'Allianz', 'aliases' => ['Allianz Seguros']],
            ['name' => 'Previsora', 'aliases' => ['La Previsora', 'Previsora Seguros']],
        ];

        foreach ($insurers as $insurer) {
            HabilitationInsurer::query()->updateOrCreate(['name' => $insurer['name']], $insurer + ['is_active' => true]);
        }

        $amounts = [
            'AUXILIAR' => 400_000_000,
            'JEFE' => 600_000_000,
            'MEDICO' => 700_000_000,
        ];

        foreach ($amounts as $process => $amount) {
            HabilitationMinInsuredAmount::query()->updateOrCreate(['process' => $process], ['min_amount' => $amount]);
        }
    }
}
