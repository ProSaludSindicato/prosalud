<?php

namespace App\Http\Requests\Habilitation;

use Illuminate\Foundation\Http\FormRequest;

class ImportHabilitationParametersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:xlsx', 'max:5120'],
            'apply' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Adjunta el archivo de Excel con los parámetros.',
            'file.mimes' => 'El archivo debe ser un Excel (.xlsx).',
            'file.max' => 'El archivo no puede superar 5 MB.',
        ];
    }
}
