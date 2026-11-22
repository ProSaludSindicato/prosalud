<?php

namespace Database\Seeders;

use App\Models\HabilitationCourseType;
use App\Models\HabilitationHospital;
use App\Models\HabilitationInsurer;
use App\Models\HabilitationMinInsuredAmount;
use App\Models\HabilitationRequirementProfile;
use Illuminate\Database\Seeder;

/**
 * Catálogos de documentos de habilitación entregados por ProSalud:
 * cursos de ProSanet (Formato_Importacion_Cursos.xlsx), monto asegurado por proceso
 * (VALOR ASEGURADO EN POLIZAS.xlsx) y cursos obligatorios por hospital y perfil
 * (CURSOS POR PROCESO Y POR HOSPITAL.xlsx). Los alias de hospitales y procesos
 * son iniciales y se ajustan desde el panel.
 */
class HabilitationCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $courses = [
            [1, 'SOPORTE VITAL BASICO', ['RCP BASICO', 'BLS', 'SOPORTE VITAL BASICO']],
            [2, 'SOPORTE VITAL AVANZADO', ['ACLS', 'RCP AVANZADO']],
            [3, 'AIEPI CLINICO (ATENCION INTEGRADA A LAS ENFERMEDADES PREVALENTES DE LA INFANCIA)', ['AIEPI']],
            [4, 'CODIGO FUCSIA (ATENCION A VICTIMAS DE VIOLENCIA SEXUAL)', ['FUCSIA', 'VIOLENCIA SEXUAL']],
            [5, 'IAMI (INSTITUCIONES AMIGAS DE LA MUJER Y LA INFANCIA)', ['IAMI']],
            [6, 'ADMINISTRACION DE MEDICAMENTOS', []],
            [7, 'TOMA DE MUESTRAS DE LABORATORIO', ['MUESTRAS DE LABORATORIO']],
            [8, 'TOMA DE MUESTRAS DE CITOLOGIA', []],
            [9, 'SEDACION', []],
            [10, 'RADIOPROTECCION (PROTECCION RADIOLOGICA)', ['PROTECCION RADIOLOGICA']],
            [11, 'TRANSFUSION SANGUINEA', []],
            [12, 'GESTION DEL DUELO', ['DUELO']],
            [13, 'CUIDADOS DEL DONANTE', []],
            [14, 'ATENCION INTEGRAL EN SALUD  A VICTIMAS DE ATAQUES CON ACIDOS O AGENTES QUIMICOS', ['AGENTES QUIMICOS', 'ATAQUES CON ACIDOS']],
            [15, 'MHGAP (FARMACODEPENDIENTES)', []],
            [16, 'CAMILLERO HOSPITALARIO', []],
            [17, 'OPERADOR DE VEHICULOS DE EMERGENCIA', []],
            [18, 'PRIMEROS AUXILIOS PARA CONDUCTORES DE AMBULANCIA Y NORMAS DE TRANSITO', []],
            [19, 'DILPOMADO EN CENTRAL DE ESTERILIZACION', []],
            [20, 'POCT', []],
            [21, 'PRIMEROS AUXILIOS', []],
            [22, 'HUMANIZACION', ['HUMANIZACION DEL SERVICIO']],
            [23, 'HIGIENE DE MANOS', ['LAVADO DE MANOS']],
            [24, 'LUCHA CONTRA LA CORRUPCION', ['ANTICORRUPCION']],
            [25, 'ENFERMEDADES TRANSMITIDAS POR VECTORES', []],
            [26, 'UCI', ['UNIDAD DE CUIDADOS INTENSIVOS']],
            [27, 'SEGURIDAD DEL PACIENTE', ['SEGURIDAD CLINICA DEL PACIENTE']],
            [28, 'CODIGO ROJO', []],
            [29, 'DENGUE', []],
            [30, 'TRIAGE', []],
            [31, 'CUIDADOS PALIATIVOS', []],
            [32, 'MANEJO DEL DOLOR', []],
            [33, 'SISTEMA DE GESTION AMBIENTAL', []],
            [34, 'TOMA DE MUESTRAS RAPIDAS VIH', []],
            [35, 'POCT - HMFS', []],
            [36, 'SICOF - HMFS', []],
            [37, 'SARLAFT HMFS', []],
            [38, 'INDUCCION HMFS', []],
            [39, 'NUTRICION - HMFS', []],
            [40, 'RCP OBSTETRICA - HMFS', []],
            [41, 'TRANSTORNOS HIPERTENSIVOS DEL EMBARAZO - HMFS', []],
            [42, 'KIT EMERGENCIAS OBSTETRICAS - HMFS', []],
            [43, 'SEPSIS OBSTETRICA - HMFS', []],
            [44, 'LABORATORIO CLINICO', []],
            [45, 'TRANSFUSION', []],
            [46, 'POLIZA DE RESPONSABILIDAD CIVIL', []],
            [47, 'BROTE DE SARAMPION', []],
            [48, 'RESPUESTA RAPIDA A BROTE DE SARAMPION Y RUBEOLA', ['SARAMPION Y RUBEOLA', 'BROTE DE SARAMPION']],
            [49, 'DIPLOMADO TELECONSULTA', []],
            [50, 'CODIGO ROJO - HMFS', []],
            [51, 'VACUNACION', []],
        ];

        $amounts = [
            'APH' => 400_000_000,
            'AUXILIAR DE ENFERMERIA' => 400_000_000,
            'AUXILIAR DE LABORATORIO' => 400_000_000,
            'AUXILIAR DE ODONTOLOGIA' => 400_000_000,
            'CITOHISTOTECNOLOGO' => 400_000_000,
            'BACTERIOLOGO' => 600_000_000,
            'ENFERMERO(A) PROFESIONAL' => 600_000_000,
            'FISIOTERAPIA' => 600_000_000,
            'FONOAUDILOGO' => 600_000_000,
            'INSTRUMENTADOR QUIRURGICO' => 600_000_000,
            'TERAPEUTA RESPIRATORIO' => 600_000_000,
            'ESPECIALISTAS' => 700_000_000,
            'MEDICO GENERAL' => 700_000_000,
            'NUTRICIONISTA' => 700_000_000,
            'ODONTOLOGO(A)' => 700_000_000,
            'GINECOLOGO(A)' => 700_000_000,
            'INTERNISTA' => 700_000_000,
            'ENDOSCOPISTA' => 700_000_000,
            'ORTOPEDISTA' => 700_000_000,
            'PATOLOGO' => 700_000_000,
            'PSIQUIATRIA' => 700_000_000,
            'CIRUJANO' => 700_000_000,
            'TOXICOLOGO' => 700_000_000,
            'REHABOLITACION CARDIACA' => 700_000_000,
            'CARDIOLOGO' => 700_000_000,
            'PEDIATRIA' => 700_000_000,
            'JEFE DE ENFERMERIA' => 600_000_000,
            'ENFERMERO PROFESIONAL' => 600_000_000,
            'TERAPEUTA RESPIRATORIA' => 600_000_000,
            'FISIOTERAPEUTA' => 600_000_000,
            'INSTRUMENTADOR' => 600_000_000,
            'FONOAUDIOLOGO' => 600_000_000,
            'BACTERIOLOGIA' => 600_000_000,
            'PROFESIONAL DE ENFERMERIA' => 600_000_000,
            'TERAPIA RESPIRATORIA' => 600_000_000,
            'AUXILIAR' => 400_000_000,
        ];

        $hospitals = [
            'LA MARIA' => ['LA MARIA', 'LAMARIA', 'HLM'],
            'HMFS BELLO' => ['HMFS', 'BELLO'],
            'RIONEGRO' => ['RIONEGRO', 'HSJD'],
        ];

        $profiles = [
            ['LA MARIA', 'AUXILIARES - PISO', ['AUXILIAR DE ENFERMERIA', 'AUXILIAR ENFERMERIA'], [1, 4, 7, 10, 12, 14, 19, 20, 22, 23, 24, 26, 27, 46, 47, 48]],
            ['LA MARIA', 'AUXILIARES VIH', [], [1, 4, 7, 20, 22, 23, 24, 27, 46]],
            ['LA MARIA', 'JEFES ASISTENCIALES', ['ENFERMERO(A) PROFESIONAL', 'ENFERMERO PROFESIONAL', 'PROFESIONAL DE ENFERMERIA', 'JEFE DE ENFERMERIA', 'COORDINADOR ENFERMERIA', 'ENFERMERIA DE APOYO'], [2, 4, 7, 12, 14, 20, 22, 23, 24, 26, 27, 29, 30, 46, 47, 48]],
            ['LA MARIA', 'JEFES VIH - INFECCIOSAS', [], [2, 4, 7, 20, 22, 23, 24, 27, 29, 46]],
            ['LA MARIA', 'APH', ['APH', 'ATENCION PREHOSPITALARIA', 'TECNOLOGO EN ATENCION PREHOSPITALARIA'], [1, 4, 12, 14, 20, 22, 23, 24, 27, 30, 46, 47, 48]],
            ['LA MARIA', 'PSICOLOGO INFECCIOSAS', ['PSICOLOGO', 'PSICOLOGIA'], [4, 12, 22, 23, 24, 27]],
            ['LA MARIA', 'BIOMEDICO', ['BIOMEDICO', 'INGENIERO BIOMEDICO'], [22, 23, 24]],
            ['LA MARIA', 'CAMILLERO', ['CAMILLERO'], [16, 21, 22, 23, 24, 27]],
            ['LA MARIA', 'FARMACIA (QUIMICO - AUX)', ['AUXILIAR DE FARMACIA', 'REGENTE DE FARMACIA', 'QUIMICO FARMACEUTICO'], [22, 23, 24, 27]],
            ['LA MARIA', 'CONDUCTOR', ['CONDUCTOR'], [21, 22, 23, 24, 27]],
            ['LA MARIA', 'INSTRUMENTADOR', ['INSTRUMENTADOR'], [10, 22, 23, 24, 27, 46]],
            ['LA MARIA', 'TERAPEUTAS Y FISIOTERASPIA', ['TERAPEUTA RESPIRATORIA', 'TERAPEUTA RESPIRATORIO', 'TERAPIA RESPIRATORIA', 'FISIOTERAPEUTA', 'FISIOTERAPIA'], [2, 4, 12, 22, 23, 24, 27, 46, 47, 48]],
            ['LA MARIA', 'TERAPEUTAS Y FISIOTERASPIA UCI', [], [2, 4, 12, 22, 23, 24, 26, 27, 46, 47, 48]],
            ['LA MARIA', 'ESPIROMETRIA', [], [4, 12, 22, 23, 24, 26, 27, 46]],
            ['LA MARIA', 'BACTERIOLOGO', ['BACTERIOLOGO', 'BACTERIOLOGIA'], [7, 11, 20, 22, 23, 24, 25, 44, 46, 47, 48]],
            ['LA MARIA', 'FONOAUDIOLOGO(A)', ['FONOAUDIOLOGO'], [1, 4, 12, 14, 22, 23, 24, 27, 46, 47, 48]],
            ['LA MARIA', 'AUX ESTERILIZACION', ['ESTERILIZACION'], [19, 22, 23, 24]],
            ['LA MARIA', 'MEDICOS VIH', ['MEDICINA VIH', 'MEDICO VIH'], [2, 4, 22, 23, 24, 27, 29, 46]],
            ['LA MARIA', 'NUTRICION', ['NUTRICION'], [4, 12, 22, 23, 24, 27, 46, 47, 48]],
            ['LA MARIA', 'ADMINISTRATIVO - MANTENIMIENTO', ['ADMINISTRATIVO'], [22, 23, 24]],
            ['HMFS BELLO', 'AUXILIARES ENFEMRERIA Y LABORATIRO', ['AUXILIAR DE ENFERMERIA', 'AUXILIAR ENFERMERIA', 'AUXILIAR DE LABORATORIO'], [1, 3, 4, 5, 6, 7, 12, 14, 22, 23, 24, 26, 27, 28, 35, 36, 37, 38, 46, 47, 48]],
            ['HMFS BELLO', 'AUX ESTERILIZACION', ['ESTERILIZACION'], [19, 22, 23, 24, 27, 36, 37, 38, 46, 47, 48]],
            ['HMFS BELLO', 'JEFES', ['ENFERMERO(A) PROFESIONAL', 'ENFERMERO PROFESIONAL', 'PROFESIONAL DE ENFERMERIA', 'JEFE DE ENFERMERIA', 'COORDINADOR ENFERMERIA', 'ENFERMERIA DE APOYO'], [2, 3, 4, 5, 6, 7, 9, 12, 14, 22, 23, 24, 26, 27, 28, 29, 30, 35, 36, 37, 38, 39, 46, 47, 48, 51]],
            ['HMFS BELLO', 'MEDICOS', ['MEDICO GENERAL', 'MEDICO(A) GENERAL'], [2, 3, 4, 5, 9, 12, 13, 14, 22, 23, 24, 27, 28, 29, 30, 31, 32, 36, 37, 38, 40, 41, 42, 43, 46, 47, 48, 50]],
            ['HMFS BELLO', 'ESPECIALISTA (CX -ENDOSCOPISTA - GINECO - PATOLOGO - INTERNISTA)', ['ESPECIALISTA', 'GINECOLOGO', 'INTERNISTA', 'ENDOSCOPISTA', 'PATOLOGO', 'CIRUJANO', 'ORTOPEDISTA', 'PEDIATRA'], [2, 3, 4, 5, 9, 12, 13, 14, 22, 23, 24, 27, 29, 31, 32, 36, 37, 38, 46, 47, 48]],
            ['HMFS BELLO', 'BACTERIOLOGO', ['BACTERIOLOGO', 'BACTERIOLOGIA'], [7, 11, 22, 23, 24, 25, 36, 37, 38, 44, 46, 47, 48]],
            ['HMFS BELLO', 'FARMACIA (QUIMICO - REGENTE - AUX)', ['AUXILIAR DE FARMACIA', 'REGENTE DE FARMACIA', 'QUIMICO FARMACEUTICO'], [22, 23, 24, 27, 36, 37, 38]],
            ['HMFS BELLO', 'NUTRICION', ['NUTRICION'], [4, 12, 22, 23, 24, 27, 46, 47, 48]],
            ['HMFS BELLO', 'ADMINISTRATIVO', ['ADMINISTRATIVO'], [22, 23, 24, 36, 37, 38]],
            ['HMFS BELLO', 'INSTRUMENTADOR', ['INSTRUMENTADOR'], [10, 22, 23, 24, 27, 36, 37, 38, 46]],
            ['HMFS BELLO', 'FONOAUDIOLOGO(A)', ['FONOAUDIOLOGO'], [1, 4, 9, 12, 14, 22, 23, 24, 27, 36, 37, 38, 46, 47, 48]],
            ['HMFS BELLO', 'PSICOLOGO - TRABAJO SOCIAL', ['PSICOLOGO', 'PSICOLOGIA', 'TRABAJADOR SOCIAL', 'TRABAJO SOCIAL'], [3, 4, 5, 12, 22, 23, 24, 27, 36, 37, 38]],
            ['HMFS BELLO', 'TERAPEUTAS Y FISIOTERASPIA UCI', ['TERAPEUTA RESPIRATORIA', 'TERAPEUTA RESPIRATORIO', 'TERAPIA RESPIRATORIA', 'FISIOTERAPEUTA', 'FISIOTERAPIA'], [2, 4, 9, 12, 22, 23, 24, 26, 27, 36, 37, 38, 46, 47, 48]],
            ['RIONEGRO', 'AUXILIARES ENFERMERIA', ['AUXILIAR DE ENFERMERIA', 'AUXILIAR ENFERMERIA'], [1, 3, 4, 5, 6, 7, 10, 12, 14, 19, 20, 22, 23, 24, 27, 46, 47, 48]],
            ['RIONEGRO', 'CONDUCTOR', ['CONDUCTOR'], [21, 22, 23, 24, 27]],
            ['RIONEGRO', 'JEFES ENFERMERIA', ['ENFERMERO(A) PROFESIONAL', 'ENFERMERO PROFESIONAL', 'PROFESIONAL DE ENFERMERIA', 'JEFE DE ENFERMERIA', 'COORDINADOR ENFERMERIA', 'ENFERMERIA DE APOYO'], [2, 3, 4, 5, 6, 7, 10, 12, 14, 19, 20, 22, 23, 24, 27, 30, 46, 47, 48]],
            ['RIONEGRO', 'CAMILLERO', ['CAMILLERO'], [16, 21, 22, 23, 24, 27]],
            ['RIONEGRO', 'APH', ['APH', 'ATENCION PREHOSPITALARIA', 'TECNOLOGO EN ATENCION PREHOSPITALARIA'], [1, 4, 12, 14, 20, 22, 23, 24, 27, 30, 46, 47, 48]],
            ['RIONEGRO', 'BACTERIOLOGO', ['BACTERIOLOGO', 'BACTERIOLOGIA'], [7, 8, 11, 22, 23, 24, 25, 44, 46, 47, 48]],
            ['RIONEGRO', 'MEDICOS', ['MEDICO GENERAL', 'MEDICO(A) GENERAL'], [2, 3, 4, 5, 9, 12, 13, 14, 22, 23, 24, 27, 29, 30, 31, 32, 46, 47, 48]],
            ['RIONEGRO', 'ESPECIALISTA (CX -ENDOSCOPISTA - GINECO - PATOLOGO - INTERNISTA)', ['ESPECIALISTA', 'GINECOLOGO', 'INTERNISTA', 'ENDOSCOPISTA', 'PATOLOGO', 'CIRUJANO', 'ORTOPEDISTA', 'PEDIATRA'], [2, 3, 4, 5, 9, 12, 13, 14, 22, 23, 24, 27, 29, 31, 32, 46, 47, 48]],
            ['RIONEGRO', 'FONOAUDIOLOGO(A)', ['FONOAUDIOLOGO'], [1, 4, 12, 14, 22, 23, 24, 27, 46, 47, 48]],
            ['RIONEGRO', 'TERAPEUTAS Y FISIOTERASPIA', ['TERAPEUTA RESPIRATORIA', 'TERAPEUTA RESPIRATORIO', 'TERAPIA RESPIRATORIA', 'FISIOTERAPEUTA', 'FISIOTERAPIA'], [2, 3, 4, 5, 12, 14, 22, 23, 24, 27, 46, 47, 48]],
            ['RIONEGRO', 'FARMACIA (REGENTE - AUX)', ['AUXILIAR DE FARMACIA', 'REGENTE DE FARMACIA'], [22, 23, 24, 27]],
            ['RIONEGRO', 'QUIMICO FARMACEUTA', ['QUIMICO FARMACEUTICO', 'QUIMICO FARMACEUTA'], [22, 23, 24, 27, 47, 48]],
            ['RIONEGRO', 'TECNOLOGO DE RX', ['TECNOLOGO DE RX', 'RADIOLOGIA', 'RAYOS X'], [10, 22, 23, 24, 27, 47, 48]],
            ['RIONEGRO', 'INSTRUMENTADOR', ['INSTRUMENTADOR'], [10, 22, 23, 24, 27, 46, 47, 48]],
            ['RIONEGRO', 'ADMINISTRATIVO', ['ADMINISTRATIVO'], [22, 23, 24]],
            ['RIONEGRO', 'FARMACIA (QUIMICO - REGENTE - AUX)', [], [22, 23, 24, 27]],
        ];

        foreach ($courses as [$prosanetId, $name, $aliases]) {
            $course = HabilitationCourseType::query()->firstOrNew(['prosanet_id' => $prosanetId]);

            if (! $course->exists) {
                $course->fill(['name' => $name, 'code' => 'PS'.$prosanetId, 'has_expiration' => true, 'is_active' => true]);
            }

            // Los alias se suman a los existentes para no perder los configurados desde Parámetros.
            $course->aliases = array_values(array_unique([...($course->aliases ?? []), ...$aliases]));
            $course->save();
        }

        foreach ($amounts as $process => $amount) {
            HabilitationMinInsuredAmount::query()->updateOrCreate(['process' => $process], ['min_amount' => $amount]);
        }

        $insurers = [
            'Seguros del Estado' => ['SEGUROS DEL ESTADO S.A.'],
            'Aseguradora Solidaria de Colombia' => ['SOLIDARIA'],
            'SURA' => ['SEGUROS GENERALES SURAMERICANA', 'SURAMERICANA', 'SURA'],
            'Chubb' => ['CHUBB SEGUROS COLOMBIA', 'CHUBB'],
            'La Previsora' => ['PREVISORA', 'LA PREVISORA S.A. COMPAÑIA DE SEGUROS'],
            'Seguros Confianza' => ['CONFIANZA', 'COMPAÑIA ASEGURADORA DE FIANZAS'],
            'Mapfre' => ['MAPFRE SEGUROS GENERALES DE COLOMBIA', 'MAPFRE'],
            'FEPASDE - S.C.A.R.E.' => ['FEPASDE', 'SCARE', 'S.C.A.R.E.', 'SOCIEDAD COLOMBIANA DE ANESTESIOLOGIA Y REANIMACION'],
        ];

        foreach ($insurers as $name => $aliases) {
            HabilitationInsurer::query()->updateOrCreate(['name' => $name], ['aliases' => $aliases, 'is_active' => true]);
        }

        $hospitalIds = [];
        foreach ($hospitals as $name => $aliases) {
            $hospitalIds[$name] = HabilitationHospital::query()->updateOrCreate(['name' => $name], ['aliases' => $aliases])->id;
        }

        $courseIds = HabilitationCourseType::query()->whereNotNull('prosanet_id')->pluck('id', 'prosanet_id');

        foreach ($profiles as [$hospital, $name, $processAliases, $prosanetIds]) {
            $profile = HabilitationRequirementProfile::query()->updateOrCreate(
                ['habilitation_hospital_id' => $hospitalIds[$hospital], 'name' => $name],
                ['process_aliases' => $processAliases],
            );

            $profile->courseTypes()->sync(collect($prosanetIds)->map(fn (int $id) => $courseIds[$id] ?? null)->filter()->values()->all());
        }
    }
}
