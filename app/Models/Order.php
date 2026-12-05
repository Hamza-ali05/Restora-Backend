<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\RejectionReasonCode;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    use BelongsToTenant, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'table_session_id',
        'dining_table_id',
        'order_number',
        'status',
        'payment_method',
        'subtotal',
        'tax',
        'total',
        'currency',
        'notes',
        'estimated_minutes',
        'confirmed_at',
        'sla_due_at',
        'preparing_at',
        'kitchen_started_at',
        'sla_breached_at',
        'sla_escalation_level',
        'ready_at',
        'delivered_at',
        'cancelled_at',
        'rejection_reason_code',
        'rejection_note',
        'confirmed_by',
        'prepared_by',
        'delivered_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'payment_method' => PaymentMethod::class,
            'rejection_reason_code' => RejectionReasonCode::class,
            'subtotal' => 'decimal:2',
            'tax' => 'decimal:2',
            'total' => 'decimal:2',
            'estimated_minutes' => 'integer',
            'confirmed_at' => 'datetime',
            'sla_due_at' => 'datetime',
            'preparing_at' => 'datetime',
            'kitchen_started_at' => 'datetime',
            'sla_breached_at' => 'datetime',
            'sla_escalation_level' => 'integer',
            'ready_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function tableSession(): BelongsTo
    {
        return $this->belongsTo(TableSession::class);
    }

    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(OrderItemAdjustment::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderStatusEvent::class)->orderBy('happened_at');
    }

    public function payment(): HasOne
    {
        return $this->hasOne(OrderPayment::class);
    }

    public function confirmedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function preparedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function deliveredByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delivered_by');
    }

    public function guestStatusLabel(): string
    {
        return $this->status->label($this);
    }
}
