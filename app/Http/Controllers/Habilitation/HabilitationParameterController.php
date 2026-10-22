<?php

namespace App\Http\Controllers\Habilitation;

use App\Http\Controllers\Controller;
use App\Http\Requests\Habilitation\HabilitationCourseTypeRequest;
use App\Http\Requests\Habilitation\HabilitationInsurerRequest;
use App\Http\Requests\Habilitation\HabilitationMinInsuredAmountRequest;
use App\Models\HabilitationCourseType;
use App\Models\HabilitationInsurer;
use App\Models\HabilitationMinInsuredAmount;
use Illuminate\Http\JsonResponse;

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
                'course_types' => HabilitationCourseType::query()->orderBy('name')->get(),
                'insurers' => HabilitationInsurer::query()->orderBy('name')->get(),
                'min_insured_amounts' => HabilitationMinInsuredAmount::query()->orderBy('process')->get(),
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

    private function saved(HabilitationCourseType|HabilitationInsurer|HabilitationMinInsuredAmount $model, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'Parámetro guardado.', 'data' => $model], $status);
    }

    private function deleted(): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'Parámetro eliminado.']);
    }
}
