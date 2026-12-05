<?php

namespace App\Models;

use App\Enums\SubscriptionStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TenantSubscription extends Model
{
    use BelongsToTenant, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'billing_period',
        'discount_percent',
        'amount',
        'status',
        'starts_at',
        'ends_at',
        'renews_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'discount_percent' => 'decimal:2',
            'amount' => 'decimal:2',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'renews_at' => 'datetime',
        ];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    /**
     * Recurring charge for the next billing cycle (stored discounted amount).
     */
    public function recurringAmount(?float $listPriceSum = null): float
    {
        if ($this->amount !== null) {
            return (float) $this->amount;
        }

        if ($listPriceSum !== null) {
            $discount = (float) $this->discount_percent;

            return round($listPriceSum * (1 - ($discount / 100)), 2);
        }

        return 0.0;
    }
}