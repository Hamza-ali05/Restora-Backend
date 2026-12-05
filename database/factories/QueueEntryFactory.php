<?php

namespace Database\Factories;

use App\Enums\QueueEntryStatus;
use App\Models\QueueEntry;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<QueueEntry>
 */
class QueueEntryFactory extends Factory
{
    protected $model = QueueEntry::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'queue_token' => (string) Str::uuid(),
            'client_token' => (string) Str::uuid(),
            'party_size' => fake()->numberBetween(1, 6),
            'guest_name' => fake()->optional()->name(),
            'guest_phone' => fake()->optional()->numerify('03#########'),
            'status' => QueueEntryStatus::Waiting,
            'assigned_table_id' => null,
            'assigned_at' => null,
            'notified_at' => null,
            'seated_at' => null,
            'hold_expires_at' => null,
            'estimated_wait_minutes_min' => null,
            'estimated_wait_minutes_max' => null,
        ];
    }

    public function waiting(): static
    {
        return $this->state(fn () => ['status' => QueueEntryStatus::Waiting]);
    }

    public function assigned(string $tableId): static
    {
        return $this->state(fn () => [
            'status' => QueueEntryStatus::Assigned,
            'assigned_table_id' => $tableId,
            'assigned_at' => now(),
            'hold_expires_at' => now()->addMinutes(10),
        ]);
    }
}
