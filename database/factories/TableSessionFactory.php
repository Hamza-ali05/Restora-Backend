<?php

namespace Database\Factories;

use App\Enums\SessionStatus;
use App\Models\DiningTable;
use App\Models\TableSession;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TableSession>
 */
class TableSessionFactory extends Factory
{
    protected $model = TableSession::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $openedAt = now();

        return [
            'tenant_id' => Tenant::factory(),
            'dining_table_id' => DiningTable::factory(),
            'guest_token' => (string) Str::uuid(),
            'guest_name' => null,
            'guest_phone' => null,
            'party_size' => null,
            'party_size_confirmed_at' => null,
            'status' => SessionStatus::Open,
            'opened_at' => $openedAt,
            'seated_at' => $openedAt,
            'first_order_at' => null,
            'food_delivered_at' => null,
            'closed_at' => null,
            'estimated_free_at' => null,
            'estimate_basis' => null,
            'close_reason' => null,
            'closed_by_user_id' => null,
        ];
    }

    public function forTable(DiningTable $table): static
    {
        return $this->state(fn () => [
            'tenant_id' => $table->tenant_id,
            'dining_table_id' => $table->id,
        ]);
    }

    public function withPartySize(int $size): static
    {
        return $this->state(fn () => [
            'party_size' => $size,
            'party_size_confirmed_at' => now(),
        ]);
    }

    public function closed(): static
    {
        return $this->state(fn () => [
            'status' => SessionStatus::Closed,
            'closed_at' => now(),
            'close_reason' => 'manager_closed',
        ]);
    }
}
