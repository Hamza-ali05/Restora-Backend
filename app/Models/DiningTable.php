<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class DiningTable extends Model
{
    use BelongsToTenant, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'code',
        'label',
        'capacity',
        'qr_token',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (DiningTable $table): void {
            if (! $table->qr_token) {
                $table->qr_token = (string) Str::uuid();
            }
        });
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(TableSession::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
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
        return $this->tenant?->url().$this->publicScanPath();
    }
}
