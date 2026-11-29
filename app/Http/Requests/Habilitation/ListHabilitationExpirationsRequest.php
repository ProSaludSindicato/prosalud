<?php

namespace App\Http\Requests\Habilitation;

use Illuminate\Foundation\Http\FormRequest;

class ListHabilitationExpirationsRequest extends FormRequest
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
            'window' => ['nullable', 'in:expired,30,60,90,all'],
            'kind' => ['nullable', 'in:course,policy'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'window.in' => 'El rango seleccionado no es válido.',
            'kind.in' => 'El tipo seleccionado no es válido.',
        ];
    }
}
