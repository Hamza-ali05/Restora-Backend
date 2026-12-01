<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\Mask;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class TableSession extends Model
{
    use BelongsToTenant, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'dining_table_id',
        'guest_token',
        'guest_name',
        'guest_phone',
        'status',
        'opened_at',
        'closed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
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
        });
    }

    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function games(): HasMany
    {
        return $this->hasMany(GameSession::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function publicPayload(): array
    {
        return [
            'id' => $this->id,
            'guest_token' => $this->guest_token,
            'guest_name' => Mask::name($this->guest_name),
            'guest_phone' => Mask::phone($this->guest_phone),
            'status' => $this->status,
            'opened_at' => $this->opened_at,
            'dining_table' => $this->relationLoaded('diningTable') || $this->diningTable
                ? [
                    'id' => $this->diningTable->id,
                    'code' => $this->diningTable->code,
                    'label' => $this->diningTable->label,
                ]
                : null,
        ];
    }
}
