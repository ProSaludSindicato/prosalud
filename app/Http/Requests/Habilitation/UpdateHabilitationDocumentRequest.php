<?php

namespace App\Http\Requests\Habilitation;

use Illuminate\Foundation\Http\FormRequest;

class UpdateHabilitationDocumentRequest extends FormRequest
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
            'data' => ['required', 'array'],
            'data.course_prosanet_id' => ['nullable', 'integer', 'exists:habilitation_course_types,prosanet_id'],
            'data.course_name' => ['nullable', 'string', 'max:255'],
            'data.hours' => ['nullable', 'integer', 'min:0'],
            'data.holder_name' => ['nullable', 'string', 'max:255'],
            'data.holder_document' => ['nullable', 'string', 'max:50'],
            'data.issuer' => ['nullable', 'string', 'max:255'],
            'data.policy_number' => ['nullable', 'string', 'max:100'],
            'data.insurer' => ['nullable', 'string', 'max:255'],
            'data.insured_name' => ['nullable', 'string', 'max:255'],
            'data.insured_document' => ['nullable', 'string', 'max:50'],
            'data.insured_amount' => ['nullable', 'integer', 'min:0'],
            'data.amount_unit' => ['nullable', 'in:COP,SMMLV'],
            'data.valid_from' => ['nullable', 'date_format:Y-m-d'],
            'data.valid_until' => ['nullable', 'date_format:Y-m-d'],
            'data.profession' => ['nullable', 'string', 'max:255'],
            'data.issued_at' => ['nullable', 'date_format:Y-m-d'],
            'data.expires_at' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'data.required' => 'Debes enviar los datos del documento.',
            'data.insured_amount.integer' => 'El monto asegurado debe ser un número entero.',
            'data.course_prosanet_id.exists' => 'El curso seleccionado no está en el catálogo de ProSanet.',
            'data.valid_from.date_format' => 'El inicio de vigencia debe tener el formato AAAA-MM-DD.',
            'data.valid_until.date_format' => 'El fin de vigencia debe tener el formato AAAA-MM-DD.',
            'data.issued_at.date_format' => 'La fecha de expedición debe tener el formato AAAA-MM-DD.',
            'data.expires_at.date_format' => 'La fecha de vencimiento debe tener el formato AAAA-MM-DD.',
        ];
    }

    /**
     * Datos del documento limitados a los campos editables.
     *
     * @return array<string, mixed>
     */
    public function documentData(): array
    {
        $fields = collect(array_keys($this->rules()))
            ->filter(fn (string $key) => str_starts_with($key, 'data.'))
            ->map(fn (string $key) => substr($key, 5))
            ->all();

        return collect($this->validated('data'))->only($fields)->all();
    }
}
