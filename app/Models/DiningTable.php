<?php

namespace App\Models;

use App\Enums\SessionStatus;
use App\Enums\TableStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Services\TenantUrlBuilder;
use Database\Factories\DiningTableFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class DiningTable extends Model
{
    /** @use HasFactory<DiningTableFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'floor_id',
        'code',
        'label',
        'capacity',
        'qr_token',
        'is_active',
        'status',
        'status_changed_at',
        'merged_into_table_id',
        'merged_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'is_active' => 'boolean',
            'status' => TableStatus::class,
            'status_changed_at' => 'datetime',
            'merged_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (DiningTable $table): void {
            if (! $table->qr_token) {
                $table->qr_token = (string) Str::uuid();
            }
            if (! $table->status_changed_at) {
                $table->status_changed_at = now();
            }
        });
    }

    public function floor(): BelongsTo
    {
        return $this->belongsTo(Floor::class);
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_table_id');
    }

    public function mergedTables(): HasMany
    {
        return $this->hasMany(self::class, 'merged_into_table_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(TableSession::class);
    }

    public function openSessions(): HasMany
    {
        return $this->sessions()->whereIn('status', SessionStatus::activeValues());
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function hasOpenSession(): bool
    {
        return $this->openSessions()->exists();
    }

    public function isQrSuspended(): bool
    {
        return $this->merged_into_table_id !== null;
    }

    public function isMergedSecondary(): bool
    {
        return $this->isQrSuspended();
    }

    public function effectiveCapacity(): int
    {
        $extra = $this->relationLoaded('mergedTables')
            ? (int) $this->mergedTables->sum('capacity')
            : (int) $this->mergedTables()->sum('capacity');

        return (int) $this->capacity + $extra;
    }

    public function regenerateQrToken(): string
    {
        $this->qr_token = (string) Str::uuid();
        $this->save();

        return $this->qr_token;
    }

    public function publicScanPath(): string
    {
        return '/t/'.$this->qr_token;
    }

    public function publicScanUrl(): string
    {
        return app(TenantUrlBuilder::class)->tableScanUrl($this);
    }
}
