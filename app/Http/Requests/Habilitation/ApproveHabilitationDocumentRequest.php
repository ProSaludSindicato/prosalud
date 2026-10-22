<?php

namespace App\Http\Requests\Habilitation;

use Illuminate\Foundation\Http\FormRequest;

class ApproveHabilitationDocumentRequest extends FormRequest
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
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'notes.max' => 'Las observaciones no pueden superar :max caracteres.',
        ];
    }
}
