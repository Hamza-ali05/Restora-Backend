<?php

namespace App\Models;

use App\Enums\QueueEntryStatus;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\QueueEntryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class QueueEntry extends Model
{
    /** @use HasFactory<QueueEntryFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'queue_token',
        'client_token',
        'party_size',
        'guest_name',
        'guest_phone',
        'status',
        'assigned_table_id',
        'assigned_at',
        'notified_at',
        'seated_at',
        'hold_expires_at',
        'reserved_from',
        'reserved_until',
        'estimated_wait_minutes_min',
        'estimated_wait_minutes_max',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'party_size' => 'integer',
            'status' => QueueEntryStatus::class,
            'assigned_at' => 'datetime',
            'notified_at' => 'datetime',
            'seated_at' => 'datetime',
            'hold_expires_at' => 'datetime',
            'reserved_from' => 'datetime',
            'reserved_until' => 'datetime',
            'estimated_wait_minutes_min' => 'integer',
            'estimated_wait_minutes_max' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (QueueEntry $entry): void {
            if (! $entry->queue_token) {
                $entry->queue_token = (string) Str::uuid();
            }
        });
    }

    public function assignedTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'assigned_table_id');
    }

    public function tableSession(): HasOne
    {
        return $this->hasOne(TableSession::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', QueueEntryStatus::activeValues());
    }

    public function scopeWaiting(Builder $query): Builder
    {
        return $query->where('status', QueueEntryStatus::Waiting);
    }

    public function holdSecondsRemaining(): int
    {
        if (! $this->hold_expires_at) {
            return 0;
        }

        return max(0, (int) now()->diffInSeconds($this->hold_expires_at, false));
    }

    /**
     * @return array<string, mixed>
     */
    public function publicPayload(?int $position = null): array
    {
        $table = $this->relationLoaded('assignedTable') ? $this->assignedTable : $this->assignedTable()->with('floor')->first();

        return [
            'id' => $this->id,
            'queue_token' => $this->queue_token,
            'party_size' => $this->party_size,
            'status' => $this->status?->value,
            'position' => $position,
            'estimated_wait' => [
                'min' => $this->estimated_wait_minutes_min,
                'max' => $this->estimated_wait_minutes_max,
            ],
            'assigned_table' => $table ? [
                'id' => $table->id,
                'label' => $table->label,
                'code' => $table->code,
                'capacity' => $table->capacity,
                'floor' => $table->floor ? [
                    'id' => $table->floor->id,
                    'name' => $table->floor->name,
                    'sort_order' => $table->floor->sort_order,
                ] : null,
            ] : null,
            'assigned_at' => $this->assigned_at,
            'hold_expires_at' => $this->hold_expires_at,
            'hold_seconds_remaining' => $this->holdSecondsRemaining(),
            'reserved_from' => $this->reserved_from,
            'reserved_until' => $this->reserved_until,
            'seated_at' => $this->seated_at,
            'created_at' => $this->created_at,
        ];
    }
}
