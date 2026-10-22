<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\HabilitationMinInsuredAmount>
 */
class HabilitationMinInsuredAmountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'process' => strtoupper(fake()->unique()->jobTitle()),
            'min_amount' => 400_000_000,
        ];
    }
}
