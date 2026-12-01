<?php

namespace App\Models;

use App\Enums\SubscriptionStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TenantSubscription extends Model
{
    use BelongsToTenant, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'subscription_plan_id',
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

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    /**
     * Recurring charge for the next billing cycle.
     * Uses the stored discounted amount while a discount remains set;
     * otherwise falls back to the plan list price for the billing period.
     */
    public function recurringAmount(?SubscriptionPlan $plan = null): float
    {
        $discount = (float) $this->discount_percent;

        if ($discount > 0 && $this->amount !== null) {
            return (float) $this->amount;
        }

        $resolvedPlan = $plan ?? $this->plan;

        if (! $resolvedPlan) {
            return (float) ($this->amount ?? 0);
        }

        return $resolvedPlan->priceForPeriod($this->billing_period ?: 'monthly');
    }
}
