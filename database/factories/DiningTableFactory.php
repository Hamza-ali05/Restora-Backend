<?php

namespace Database\Factories;

use App\Enums\TableStatus;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DiningTable>
 */
class DiningTableFactory extends Factory
{
    protected $model = DiningTable::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $code = strtoupper(fake()->unique()->bothify('T-##'));

        return [
            'tenant_id' => Tenant::factory(),
            'floor_id' => function (array $attributes) {
                return Floor::factory()->create([
                    'tenant_id' => $attributes['tenant_id'],
                ])->id;
            },
            'code' => $code,
            'label' => $code,
            'capacity' => fake()->randomElement([2, 4, 6, 8]),
            'qr_token' => (string) Str::uuid(),
            'is_active' => true,
            'status' => TableStatus::Available,
            'status_changed_at' => now(),
        ];
    }
}
