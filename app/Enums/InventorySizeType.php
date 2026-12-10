<?php

namespace App\Enums;

use Illuminate\Support\Str;

/**
 * Which size reported in the sociodemographic survey applies to an inventory product.
 */
enum InventorySizeType: string
{
    case Clothing = 'clothing';
    case Footwear = 'footwear';

    private const FOOTWEAR_KEYWORDS = ['zapato', 'sandalia', 'calzado', 'bota', 'tenis', 'zueco', 'crocs', 'chancla'];

    private const LETTER_SIZES = ['XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL', '2XL', '3XL', '4XL', '5XL'];

    /**
     * Infer the size type from the product name, its subcategory and the sizes of its variants.
     *
     * Plain numeric sizes without a footwear keyword are left unclassified: they may be trouser
     * sizes, which the survey does not ask for.
     *
     * @param  array<int, string|null>  $variantSizes
     */
    public static function forProduct(string $productName, ?string $subcategoryName, array $variantSizes): ?self
    {
        $sizes = array_values(array_filter(
            array_map(fn (?string $size): string => strtoupper(trim((string) $size)), $variantSizes),
            fn (string $size): bool => $size !== '',
        ));

        if ($sizes === []) {
            return null;
        }

        $haystack = Str::lower(Str::ascii($productName.' '.($subcategoryName ?? '')));

        if (Str::contains($haystack, self::FOOTWEAR_KEYWORDS)) {
            return self::Footwear;
        }

        foreach ($sizes as $size) {
            if (in_array($size, self::LETTER_SIZES, true)) {
                return self::Clothing;
            }
        }

        foreach ($sizes as $size) {
            if (preg_match('/^\d{2}\s*-\s*\d{2}$/', $size)) {
                return self::Footwear;
            }
        }

        return null;
    }
}
