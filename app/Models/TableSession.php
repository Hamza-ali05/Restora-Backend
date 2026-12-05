<?php

namespace App\Models;

use App\Enums\EstimateBasis;
use App\Enums\SessionCloseReason;
use App\Enums\SessionStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Services\TurnaroundEstimator;
use App\Support\Mask;
use Database\Factories\TableSessionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class TableSession extends Model
{
    /** @use HasFactory<TableSessionFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'dining_table_id',
        'queue_entry_id',
        'guest_token',
        'guest_name',
        'guest_phone',
        'party_size',
        'party_size_confirmed_at',
        'status',
        'opened_at',
        'seated_at',
        'first_order_at',
        'food_delivered_at',
        'closed_at',
        'estimated_free_at',
        'estimate_basis',
        'close_reason',
        'closed_by_user_id',
        'open_to_play',
        'game_nickname',
        'game_presence_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'party_size' => 'integer',
            'party_size_confirmed_at' => 'datetime',
            'status' => SessionStatus::class,
            'opened_at' => 'datetime',
            'seated_at' => 'datetime',
            'first_order_at' => 'datetime',
            'food_delivered_at' => 'datetime',
            'closed_at' => 'datetime',
            'estimated_free_at' => 'datetime',
            'estimate_basis' => EstimateBasis::class,
            'close_reason' => SessionCloseReason::class,
            'open_to_play' => 'boolean',
            'game_presence_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (TableSession $session): void {
            if (! $session->guest_token) {
                $session->guest_token = (string) Str::uuid();
            }
            if (! $session->opened_at) {
                $session->opened_at = now();
            }
            if (! $session->seated_at) {
                $session->seated_at = $session->opened_at;
            }
            if (! $session->status) {
                $session->status = SessionStatus::Open;
            }
        });
    }

    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    public function queueEntry(): BelongsTo
    {
        return $this->belongsTo(QueueEntry::class);
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function games(): HasMany
    {
        return $this->hasMany(GameSession::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', '!=', SessionStatus::Closed->value);
    }

    public function requiresPartySize(): bool
    {
        return $this->party_size_confirmed_at === null;
    }

    /**
     * @return array<string, mixed>
     */
    public function publicPayload(): array
    {
        $estimator = app(TurnaroundEstimator::class);
        $range = $estimator->estimateRange($this);

        return [
            'id' => $this->id,
            'guest_token' => $this->guest_token,
            'guest_name' => Mask::name($this->guest_name),
            'guest_phone' => Mask::phone($this->guest_phone),
            'status' => $this->status?->value ?? $this->status,
            'party_size' => $this->party_size,
            'requires_party_size' => $this->requiresPartySize(),
            'opened_at' => $this->opened_at,
            'seated_at' => $this->seated_at,
            'estimated_free_at' => $this->estimated_free_at,
            'estimate_basis' => $this->estimate_basis?->value,
            'estimate_range' => $range,
            'dining_table' => $this->relationLoaded('diningTable') || $this->diningTable
                ? [
                    'id' => $this->diningTable->id,
                    'code' => $this->diningTable->code,
                    'label' => $this->diningTable->label,
                    'capacity' => $this->diningTable->capacity,
                ]
                : null,
        ];
    }
}
