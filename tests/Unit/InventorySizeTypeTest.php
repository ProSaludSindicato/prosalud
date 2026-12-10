<?php

namespace Tests\Unit;

use App\Enums\InventorySizeType;
use PHPUnit\Framework\TestCase;

class InventorySizeTypeTest extends TestCase
{
    public function test_letter_sizes_are_clothing(): void
    {
        $this->assertSame(
            InventorySizeType::Clothing,
            InventorySizeType::forProduct('Pijama Jefe', 'Pijama', ['XS', 'M', '2XL']),
        );
    }

    public function test_footwear_keyword_in_name_or_subcategory_wins(): void
    {
        $this->assertSame(InventorySizeType::Footwear, InventorySizeType::forProduct('Zapatos Auxiliar', null, ['39']));
        $this->assertSame(InventorySizeType::Footwear, InventorySizeType::forProduct('Modelo 2026', 'Calzado', ['38']));
        $this->assertSame(InventorySizeType::Footwear, InventorySizeType::forProduct('Sandalia', 'Sandalia', ['35', '39-40']));
    }

    public function test_footwear_ranges_without_keyword_are_footwear(): void
    {
        $this->assertSame(
            InventorySizeType::Footwear,
            InventorySizeType::forProduct('Antideslizante', null, ['37 - 38', '39-40']),
        );
    }

    public function test_plain_numeric_sizes_without_keyword_stay_unclassified(): void
    {
        $this->assertNull(InventorySizeType::forProduct('Pantalón', 'Pantalón', ['30', '32', '34']));
    }

    public function test_products_without_sizes_are_unclassified(): void
    {
        $this->assertNull(InventorySizeType::forProduct('Tapabocas N95', 'Tapabocas', []));
        $this->assertNull(InventorySizeType::forProduct('Zapatos', 'Zapatos', [null, '']));
    }
}
