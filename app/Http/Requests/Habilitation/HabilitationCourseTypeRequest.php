<?php

namespace App\Http\Requests\Habilitation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HabilitationCourseTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'prosanet_id' => ['nullable', 'integer', 'min:1', Rule::unique('habilitation_course_types', 'prosanet_id')->ignore($this->route('courseType'))],
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', Rule::unique('habilitation_course_types', 'code')->ignore($this->route('courseType'))],
            'aliases' => ['nullable', 'array'],
            'aliases.*' => ['string', 'max:255'],
            'has_expiration' => ['required', 'boolean'],
            'validity_months' => ['nullable', 'integer', 'min:1', 'max:240'],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'prosanet_id.unique' => 'Ya existe un curso con ese ID de ProSanet.',
            'name.required' => 'El nombre del curso es obligatorio.',
            'code.required' => 'El código del curso es obligatorio.',
            'code.unique' => 'Ya existe un curso con ese código.',
            'has_expiration.required' => 'Indica si el curso tiene fecha de vencimiento.',
            'validity_months.integer' => 'La vigencia debe ser un número de meses.',
        ];
    }
}
