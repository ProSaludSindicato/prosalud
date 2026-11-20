<?php

namespace App\Http\Requests\Habilitation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HabilitationRequirementProfileRequest extends FormRequest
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
            'habilitation_hospital_id' => ['required', 'integer', 'exists:habilitation_hospitals,id'],
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('habilitation_requirement_profiles', 'name')
                    ->where('habilitation_hospital_id', $this->input('habilitation_hospital_id'))
                    ->ignore($this->route('profile')),
            ],
            'process_aliases' => ['nullable', 'array'],
            'process_aliases.*' => ['string', 'max:255'],
            'course_prosanet_ids' => ['nullable', 'array'],
            'course_prosanet_ids.*' => ['integer', 'exists:habilitation_course_types,prosanet_id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'habilitation_hospital_id.required' => 'Selecciona el hospital del perfil.',
            'name.required' => 'El nombre del perfil es obligatorio.',
            'name.unique' => 'Ya existe un perfil con ese nombre en el hospital.',
            'course_prosanet_ids.*.exists' => 'Uno de los cursos seleccionados no está en el catálogo.',
        ];
    }
}
