<?php

namespace App\Http\Requests\Habilitation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HabilitationHospitalRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255', Rule::unique('habilitation_hospitals', 'name')->ignore($this->route('hospital'))],
            'aliases' => ['nullable', 'array'],
            'aliases.*' => ['string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'El nombre del hospital es obligatorio.',
            'name.unique' => 'Ya existe un hospital con ese nombre.',
        ];
    }
}
