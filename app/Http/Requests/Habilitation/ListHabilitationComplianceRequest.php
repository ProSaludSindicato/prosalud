<?php

namespace App\Http\Requests\Habilitation;

use Illuminate\Foundation\Http\FormRequest;

class ListHabilitationComplianceRequest extends FormRequest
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
            'hospital_id' => ['nullable', 'integer', 'exists:habilitation_hospitals,id'],
            'status' => ['nullable', 'in:pending,compliant,unmapped,union_staff'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'hospital_id.exists' => 'El hospital seleccionado no existe.',
            'status.in' => 'El estado seleccionado no es válido.',
        ];
    }
}
