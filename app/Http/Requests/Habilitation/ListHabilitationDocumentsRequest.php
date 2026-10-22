<?php

namespace App\Http\Requests\Habilitation;

use App\Enums\HabilitationDocumentKind;
use App\Enums\HabilitationDocumentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListHabilitationDocumentsRequest extends FormRequest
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
            'status' => ['nullable', Rule::enum(HabilitationDocumentStatus::class)],
            'kind' => ['nullable', Rule::enum(HabilitationDocumentKind::class)],
            'search' => ['nullable', 'string', 'max:100'],
            'exported' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.enum' => 'El estado seleccionado no es válido.',
            'kind.enum' => 'El tipo de documento seleccionado no es válido.',
            'to.after_or_equal' => 'La fecha final debe ser igual o posterior a la inicial.',
        ];
    }
}
