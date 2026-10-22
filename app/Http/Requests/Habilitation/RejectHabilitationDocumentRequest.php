<?php

namespace App\Http\Requests\Habilitation;

use Illuminate\Foundation\Http\FormRequest;

class RejectHabilitationDocumentRequest extends FormRequest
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
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Indica el motivo del rechazo; se enviará al afiliado.',
            'reason.min' => 'El motivo del rechazo debe tener al menos :min caracteres.',
        ];
    }
}
