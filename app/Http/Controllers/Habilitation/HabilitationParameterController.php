<?php

namespace App\Http\Controllers\Habilitation;

use App\Http\Controllers\Controller;
use App\Http\Requests\Habilitation\HabilitationCourseTypeRequest;
use App\Http\Requests\Habilitation\HabilitationHospitalRequest;
use App\Http\Requests\Habilitation\HabilitationInsurerRequest;
use App\Http\Requests\Habilitation\HabilitationMinInsuredAmountRequest;
use App\Http\Requests\Habilitation\HabilitationRequirementProfileRequest;
use App\Http\Requests\Habilitation\ImportHabilitationParametersRequest;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationHospital;
use App\Models\HabilitationInsurer;
use App\Models\HabilitationMinInsuredAmount;
use App\Models\HabilitationRequirementProfile;
use App\Services\Habilitation\HabilitationParameterSpreadsheetService;
use Illuminate\Http\JsonResponse;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Parámetros de validación: catálogo de cursos, aseguradoras aceptadas y montos mínimos por proceso.
 */
class HabilitationParameterController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'course_types' => HabilitationCourseType::query()->orderByRaw('prosanet_id is null')->orderBy('prosanet_id')->orderBy('name')->get(),
                'insurers' => HabilitationInsurer::query()->orderBy('name')->get(),
                'min_insured_amounts' => HabilitationMinInsuredAmount::query()->orderBy('process')->get(),
                'hospitals' => HabilitationHospital::query()
                    ->with(['profiles' => fn ($query) => $query->orderBy('name'), 'profiles.courseTypes:id,prosanet_id,name'])
                    ->orderBy('name')
                    ->get()
                    ->map(fn (HabilitationHospital $hospital) => [
                        'id' => $hospital->id,
                        'name' => $hospital->name,
                        'aliases' => $hospital->aliases ?? [],
                        'profiles' => $hospital->profiles->map(fn (HabilitationRequirementProfile $profile) => [
                            'id' => $profile->id,
                            'habilitation_hospital_id' => $hospital->id,
                            'name' => $profile->name,
                            'process_aliases' => $profile->process_aliases ?? [],
                            'course_prosanet_ids' => $profile->courseTypes->pluck('prosanet_id')->filter()->sort()->values(),
                        ]),
                    ]),
            ],
        ]);
    }

    public function storeCourseType(HabilitationCourseTypeRequest $request): JsonResponse
    {
        return $this->saved(HabilitationCourseType::query()->create($request->validated()), 201);
    }

    public function updateCourseType(HabilitationCourseTypeRequest $request, HabilitationCourseType $courseType): JsonResponse
    {
        $courseType->update($request->validated());

        return $this->saved($courseType);
    }

    public function destroyCourseType(HabilitationCourseType $courseType): JsonResponse
    {
        $courseType->delete();

        return $this->deleted();
    }

    public function storeInsurer(HabilitationInsurerRequest $request): JsonResponse
    {
        return $this->saved(HabilitationInsurer::query()->create($request->validated()), 201);
    }

    public function updateInsurer(HabilitationInsurerRequest $request, HabilitationInsurer $insurer): JsonResponse
    {
        $insurer->update($request->validated());

        return $this->saved($insurer);
    }

    public function destroyInsurer(HabilitationInsurer $insurer): JsonResponse
    {
        $insurer->delete();

        return $this->deleted();
    }

    public function storeMinInsuredAmount(HabilitationMinInsuredAmountRequest $request): JsonResponse
    {
        return $this->saved(HabilitationMinInsuredAmount::query()->create($request->validated()), 201);
    }

    public function updateMinInsuredAmount(HabilitationMinInsuredAmountRequest $request, HabilitationMinInsuredAmount $minInsuredAmount): JsonResponse
    {
        $minInsuredAmount->update($request->validated());

        return $this->saved($minInsuredAmount);
    }

    public function destroyMinInsuredAmount(HabilitationMinInsuredAmount $minInsuredAmount): JsonResponse
    {
        $minInsuredAmount->delete();

        return $this->deleted();
    }

    public function updateHospital(HabilitationHospitalRequest $request, HabilitationHospital $hospital): JsonResponse
    {
        $hospital->update($request->validated());

        return response()->json(['success' => true, 'message' => 'Hospital actualizado.', 'data' => $hospital]);
    }

    public function storeProfile(HabilitationRequirementProfileRequest $request): JsonResponse
    {
        return $this->savedProfile(new HabilitationRequirementProfile, $request, 201);
    }

    public function updateProfile(HabilitationRequirementProfileRequest $request, HabilitationRequirementProfile $profile): JsonResponse
    {
        return $this->savedProfile($profile, $request);
    }

    public function destroyProfile(HabilitationRequirementProfile $profile): JsonResponse
    {
        $profile->delete();

        return $this->deleted();
    }

    /**
     * Excel con todos los parámetros actuales, para editarlos y volver a importarlos.
     */
    public function exportSpreadsheet(HabilitationParameterSpreadsheetService $spreadsheets): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'habilitation_parameters_');
        (new Xlsx($spreadsheets->export()))->save($path);

        return response()->download($path, 'Parametros_Habilitacion_'.now()->format('Ymd').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    /**
     * Revisa el Excel y devuelve el resumen de cambios; con apply=true los guarda si no hay errores.
     */
    public function importSpreadsheet(ImportHabilitationParametersRequest $request, HabilitationParameterSpreadsheetService $spreadsheets): JsonResponse
    {
        $result = $spreadsheets->import($request->file('file')->getRealPath(), $request->boolean('apply'));

        return response()->json([
            'success' => $result['errors'] === [],
            'message' => match (true) {
                $result['errors'] !== [] => 'El archivo tiene errores; corrígelos y vuelve a cargarlo. No se guardó ningún cambio.',
                $result['applied'] => 'Parámetros actualizados.',
                default => 'Archivo revisado. Confirma para guardar los cambios.',
            },
            'data' => $result,
        ], $result['errors'] === [] ? 200 : 422);
    }

    private function savedProfile(HabilitationRequirementProfile $profile, HabilitationRequirementProfileRequest $request, int $status = 200): JsonResponse
    {
        $profile->fill($request->safe()->only(['habilitation_hospital_id', 'name', 'process_aliases']))->save();
        $profile->courseTypes()->sync(
            HabilitationCourseType::query()->whereIn('prosanet_id', $request->validated('course_prosanet_ids', []))->pluck('id')
        );

        return response()->json(['success' => true, 'message' => 'Perfil guardado.', 'data' => $profile->load('courseTypes:id,prosanet_id,name')], $status);
    }

    private function saved(HabilitationCourseType|HabilitationInsurer|HabilitationMinInsuredAmount $model, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'Parámetro guardado.', 'data' => $model], $status);
    }

    private function deleted(): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'Parámetro eliminado.']);
    }
}
