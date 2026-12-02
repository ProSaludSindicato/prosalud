<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class ValidInventorySize implements ValidationRule
{
    private const LETTER_SIZES = ['XS', 'S', 'M', 'L', 'XL', 'XXL', '2XL', '3XL', '4XL', '5XL'];

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (empty($value)) {
            return;
        }

        $normalized = strtoupper(trim((string) $value));

        if (in_array($normalized, self::LETTER_SIZES, true) || $this->isValidNumericSize($value) || $this->isValidFootwearRange($normalized)) {
            return;
        }

        $fail('La talla debe ser una de las siguientes: XS, S, M, L, XL, XXL, 3XL, 4XL, 5XL, un número entre 6-18, 28-44, o un rango de calzado como "37 - 38".');
    }

    private function isValidNumericSize(mixed $value): bool
    {
        if (! is_numeric($value)) {
            return false;
        }

        $size = intval($value);

        return ($size >= 6 && $size <= 18) || ($size >= 28 && $size <= 44);
    }

    private function isValidFootwearRange(string $value): bool
    {
        if (! preg_match('/^(\d{2})\s*-\s*(\d{2})$/', $value, $matches)) {
            return false;
        }

        return $this->isValidNumericSize($matches[1]) && $this->isValidNumericSize($matches[2]);
    }
}
