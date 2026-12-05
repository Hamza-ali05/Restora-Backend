<?php

namespace Database\Factories;

use App\Enums\InventoryUnit;
use App\Models\InventoryItem;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<InventoryItem>
 */
class InventoryItemFactory extends Factory
{
    protected $model = InventoryItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'name' => fake()->unique()->words(2, true),
            'sku' => strtoupper(Str::random(8)),
            'unit' => fake()->randomElement(InventoryUnit::cases()),
            'category' => fake()->randomElement(['produce', 'dairy', 'protein', 'dry', 'beverage', null]),
            'current_quantity' => 0,
            'reorder_level' => fake()->randomFloat(3, 1, 50),
            'cost_per_unit' => fake()->randomFloat(4, 0.1, 20),
            'is_active' => true,
        ];
    }
}
