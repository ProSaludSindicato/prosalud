<?php

namespace App\Http\Requests\Habilitation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HabilitationMinInsuredAmountRequest extends FormRequest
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
            'process' => ['required', 'string', 'max:255', Rule::unique('habilitation_min_insured_amounts', 'process')->ignore($this->route('minInsuredAmount'))],
            'min_amount' => ['required', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'process.required' => 'El proceso es obligatorio.',
            'process.unique' => 'Ya existe un monto configurado para ese proceso.',
            'min_amount.required' => 'El monto mínimo asegurado es obligatorio.',
            'min_amount.integer' => 'El monto mínimo debe ser un número entero en pesos.',
        ];
    }
}
