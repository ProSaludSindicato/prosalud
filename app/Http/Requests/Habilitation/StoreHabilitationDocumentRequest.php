<?php

namespace App\Http\Requests\Habilitation;

use App\Enums\HabilitationDocumentKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreHabilitationDocumentRequest extends FormRequest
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
            'kind' => ['required', Rule::enum(HabilitationDocumentKind::class)],
            'files' => ['required', 'array', 'min:1', 'max:'.config('habilitation.max_files_per_upload')],
            'files.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.config('habilitation.max_file_size_kb')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $maxMb = round(config('habilitation.max_file_size_kb') / 1024);

        return [
            'kind.required' => 'Selecciona si el documento es un curso o una póliza.',
            'kind.enum' => 'El tipo de documento debe ser curso o póliza.',
            'files.required' => 'Debes adjuntar al menos un documento.',
            'files.max' => 'Puedes adjuntar máximo :max documentos por envío.',
            'files.*.mimes' => 'Solo se permiten archivos PDF, JPG o PNG.',
            'files.*.max' => "Cada archivo debe pesar máximo {$maxMb} MB.",
        ];
    }
}
